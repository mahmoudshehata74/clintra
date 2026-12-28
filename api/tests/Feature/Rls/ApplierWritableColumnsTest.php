<?php

use Illuminate\Support\Str;

/**
 * A device sends the whole row it holds; the applier writes only what
 * clintra_app may update. A column the role may not update is left alone
 * when the op carries its stored value, and refuses the op
 * (column_not_writable) when the op would change it — whatever rule of the
 * applier would or would not have caught it first. The grants are the
 * columns devices change.
 */

/** @return array{credential: array, row: array<string, mixed>} */
function writableMemberFixture(): array
{
    $credential = makeAuthenticatedDevice();
    $test = test();
    $memberId = $test->makeMembership($test->makeUser('member-'.Str::random(6)), $credential['orgId'], ['role' => 'assistant', 'display_name' => 'سارة']);

    return ['credential' => $credential, 'row' => (array) $test->fx()->table('memberships')->where('id', $memberId)->first()];
}

/** The whole stored row as a device sends it, with `$changes`. */
function memberUpdateOp(array $row, array $changes): array
{
    // Username and permissions only ever change through the online endpoints;
    // a device never sends them in a sync op.
    $payload = array_diff_key(array_merge($row, $changes), ['username' => true, 'permissions' => true]);

    return [
        'op_id' => (string) Str::uuid(), 'entity' => 'memberships', 'entity_id' => $row['id'], 'action' => 'update',
        'payload' => $payload, 'created_at' => now()->toIso8601String(), 'base_rev' => (int) $row['rev'],
    ];
}

test('clintra_app may update only the columns devices change, on memberships and practitioners', function () {
    $columns = fn (string $table) => collect($this->asOwner()->select(
        "SELECT column_name FROM information_schema.column_privileges
         WHERE table_name = ? AND grantee = 'clintra_app' AND privilege_type = 'UPDATE' ORDER BY column_name", [$table]
    ))->pluck('column_name')->all();
    $tableLevel = fn (string $table) => collect($this->asOwner()->select(
        "SELECT privilege_type FROM information_schema.role_table_grants
         WHERE table_name = ? AND grantee = 'clintra_app' AND privilege_type = 'UPDATE'", [$table]
    ))->all();

    expect($columns('memberships'))->toBe(['display_name', 'is_active', 'location_scope', 'permissions', 'pin_hash', 'pin_salt', 'practitioner_scope', 'role']);
    // specialty_id since P6: the doctor's form, the owner's choice (2026_09_12_000094_add_system_specialty_forms.php).
    expect($columns('practitioners'))->toBe(['full_name', 'specialty_id', 'syndicate_number', 'title']);
    expect($tableLevel('memberships'))->toBe([]);
    expect($tableLevel('practitioners'))->toBe([]);
});

test('a whole-row update that changes only a writable column is accepted, the fixed columns untouched', function () {
    ['credential' => $credential, 'row' => $row] = writableMemberFixture();
    $op = memberUpdateOp($row, ['display_name' => 'سارة حسن']);

    pushOps($credential['token'], [$op])->assertOk()->assertJson(['results' => [['op_id' => $op['op_id'], 'status' => 'accepted', 'rev' => (int) $row['rev'] + 1]]]);

    $stored = $this->fx()->table('memberships')->where('id', $row['id'])->first();
    expect([$stored->display_name, $stored->user_id, $stored->org_id, $stored->practitioner_id])
        ->toBe(['سارة حسن', $row['user_id'], $row['org_id'], $row['practitioner_id']]);
    $this->fx()->table('audit_log')->where('entity_id', $row['id'])->delete();
    $this->fx()->table('sync_ledger')->where('op_id', $op['op_id'])->delete();
});

test('an op that would change a column clintra_app may not update is refused, and nothing is written', function (string $column, string $reason) {
    ['credential' => $credential, 'row' => $row] = writableMemberFixture();
    $value = match ($column) {
        'user_id' => $this->makeUser('other-'.Str::random(6), $credential['orgId']),
        'practitioner_id' => $this->makePractitioner($credential['orgId'], $this->makeSpecialtyTemplate(null), 'د. آخر'),
    };
    $op = memberUpdateOp($row, [$column => $value, 'display_name' => 'اسم جديد']);

    pushOps($credential['token'], [$op])->assertOk()
        ->assertJson(['results' => [['op_id' => $op['op_id'], 'status' => 'rejected', 'reason' => $reason]]]);

    $stored = $this->fx()->table('memberships')->where('id', $row['id'])->first();
    expect([$stored->$column, $stored->display_name, (int) $stored->rev])->toBe([$row[$column], 'سارة', (int) $row['rev']]);
    expect($this->fx()->table('sync_ledger')->where('op_id', $op['op_id'])->exists())->toBeFalse();
})->with([
    // No other rule covers a membership's user: the grant does.
    'user_id' => ['user_id', 'column_not_writable'],
    // The doctor link changes online only; an earlier rule already refuses it.
    'practitioner_id' => ['practitioner_id', 'permission_denied'],
]);

test('a fixed column carrying its stored value in another spelling is not a change: compared by Postgres, not as text', function () {
    ['credential' => $credential, 'row' => $row] = writableMemberFixture();
    $op = memberUpdateOp($row, ['display_name' => 'سارة ح', 'user_id' => strtoupper($row['user_id'])]);

    pushOps($credential['token'], [$op])->assertOk()->assertJson(['results' => [['op_id' => $op['op_id'], 'status' => 'accepted']]]);

    expect($this->fx()->table('memberships')->where('id', $row['id'])->value('display_name'))->toBe('سارة ح');
    $this->fx()->table('audit_log')->where('entity_id', $row['id'])->delete();
    $this->fx()->table('sync_ledger')->where('op_id', $op['op_id'])->delete();
});

test('an update naming a column the table does not have fails alone; the rest of its push is written', function () {
    ['credential' => $credential, 'row' => $row] = writableMemberFixture();
    $stray = memberUpdateOp($row, ['display_name' => 'لن يُكتب', 'nickname' => 'x']);
    $next = patientOp($credential['orgId']);

    $results = pushOps($credential['token'], [$stray, $next])->assertOk()->json('results');

    expect([$results[0]['status'], $results[1]['status']])->toBe(['failed', 'accepted']);
    expect($this->fx()->table('patients')->where('id', $next['entity_id'])->exists())->toBeTrue();
    expect($this->fx()->table('memberships')->where('id', $row['id'])->value('display_name'))->toBe('سارة');
    $this->fx()->table('audit_log')->where('entity_id', $next['entity_id'])->delete();
    $this->fx()->table('sync_ledger')->where('op_id', $next['op_id'])->delete();
    $this->fx()->table('patients')->where('id', $next['entity_id'])->delete();
});

<?php

use Illuminate\Support\Str;
use Tests\Support\IdentityHarness;

/**
 * Prescriptions, phase 2 (docs/design-phase-2-4.md, P3; docs/schema.md's v33
 * additions): 2026_09_12_000092_add_prescription_durations_and_templates.php
 * and SyncOpApplier's saved-list and duration rules.
 */

/**
 * A saved list's world: an authenticated device (an unenforced clinic) and a practitioner.
 *
 * @return array{credential: array, practitionerId: string}
 */
function rxListFixture(?array $credential = null): array
{
    $test = test();
    $credential ??= makeAuthenticatedDevice();
    $orgId = $credential['orgId'];
    $test->cleanupFirst(fn () => forgetRxLists($orgId));

    return [
        'credential' => $credential,
        'practitionerId' => $test->makePractitioner($orgId, $test->makeSpecialtyTemplate(null)),
    ];
}

function forgetRxLists(string $orgId): void
{
    $fx = test()->fx();
    $fx->table('audit_log')->where('org_id', $orgId)->where('entity', 'prescription_templates')->delete();
    $fx->table('sync_ledger')->where('org_id', $orgId)->where('entity', 'prescription_templates')->delete();
    $fx->table('prescription_templates')->where('org_id', $orgId)->delete();
}

/** One drug line as a saved list holds it. */
function rxListItem(array $overrides = []): array
{
    return array_merge([
        'name' => 'Amlodipine 5mg', 'form' => 'Tablet', 'instructions' => 'قرص مرة يوميًا', 'duration' => 'شهر',
        'duration_days' => 30, 'is_ongoing' => false, 'note' => null,
    ], $overrides);
}

function rxListRow(array $fixture, array $overrides = []): array
{
    return array_merge([
        'id' => (string) Str::uuid(),
        'org_id' => $fixture['credential']['orgId'],
        'practitioner_id' => $fixture['practitionerId'],
        'name' => 'ضغط: أول شهر',
        'items' => [rxListItem(), rxListItem(['name' => 'Bisoprolol 2.5mg', 'duration' => null, 'duration_days' => null, 'is_ongoing' => true])],
        'archived_at' => null,
        'created_by' => $fixture['credential']['membershipId'],
        'created_at' => '2026-12-20T10:00:00+02:00',
    ], $overrides);
}

function rxListOp(array $row, string $action = 'create', int $baseRev = 1): array
{
    return withBaseRev([
        'op_id' => (string) Str::uuid(), 'entity' => 'prescription_templates', 'entity_id' => $row['id'], 'action' => $action,
        'payload' => $action === 'delete' ? null : $row, 'created_at' => now()->toIso8601String(),
    ], ['base_rev' => $baseRev]);
}

function storedRxList(string $id): ?array
{
    $row = test()->fx()->table('prescription_templates')->where('id', $id)->first();

    return $row === null ? null : (array) $row;
}

// --- Structure ---------------------------------------------------------------

test('prescription_templates is forced under RLS by organization and practitioner, keys bound, and no DELETE grant', function () {
    $flags = $this->fx()->selectOne("SELECT relrowsecurity, relforcerowsecurity FROM pg_class WHERE relname = 'prescription_templates'");
    expect([$flags->relrowsecurity, $flags->relforcerowsecurity])->toBe([true, true]);

    $grants = collect($this->asOwner()->select(
        "SELECT privilege_type FROM information_schema.role_table_grants
         WHERE table_name = 'prescription_templates' AND grantee = 'clintra_app' ORDER BY privilege_type"
    ))->pluck('privilege_type')->all();
    expect($grants)->toBe(['INSERT', 'SELECT']);

    $policy = collect($this->fx()->select(
        "SELECT policyname, cmd, qual, with_check FROM pg_policies WHERE tablename = 'prescription_templates'"
    ))->map(fn ($p) => [$p->policyname, $p->cmd, $p->qual === $p->with_check, str_contains($p->qual, 'allowed_practitioners()')])->all();
    expect($policy)->toBe([['prescription_templates_scope', 'ALL', true, true]]);

    $bound = collect($this->fx()->select(<<<'SQL'
        SELECT a.attname FROM pg_constraint k JOIN pg_attribute a ON a.attrelid = k.conrelid AND a.attnum = k.conkey[1]
        WHERE k.conrelid = 'prescription_templates'::regclass AND k.contype = 'f' AND cardinality(k.conkey) = 2 ORDER BY 1
    SQL))->pluck('attname')->all();
    expect($bound)->toBe(['created_by', 'practitioner_id']);

    $columns = collect($this->asOwner()->select(
        "SELECT column_name FROM information_schema.column_privileges
         WHERE table_name = 'prescription_items' AND grantee = 'clintra_app' AND privilege_type = 'UPDATE' ORDER BY column_name"
    ))->pluck('column_name')->all();
    expect($columns)->toContain('duration_days', 'is_ongoing');
});

// --- Accepted writes -----------------------------------------------------------

test('a saved list is created, renamed and archived; an active name is one per practitioner', function () {
    $fixture = rxListFixture();
    $token = $fixture['credential']['token'];
    $row = rxListRow($fixture);

    pushOps($token, [rxListOp($row)])->assertOk()->assertJsonPath('results.0.status', 'accepted');
    $stored = storedRxList($row['id']);
    // jsonb keeps the keys, not their order.
    expect(json_decode($stored['items'], true))->toEqual($row['items']);

    $same = rxListRow($fixture, ['name' => '  ضغط: أول شهر ']);
    pushOps($token, [rxListOp($same)])->assertOk()
        ->assertJson(['results' => [['status' => 'rejected', 'reason' => 'conflict_template_name_taken']]]);
    expect(storedRxList($same['id']))->toBeNull();

    $renamed = array_merge($row, ['name' => 'ضغط']);
    pushOps($token, [rxListOp($renamed, 'update', 1)])->assertOk()->assertJsonPath('results.0.status', 'accepted');
    $archived = array_merge($renamed, ['archived_at' => now()->toIso8601String()]);
    pushOps($token, [rxListOp($archived, 'update', 2)])->assertOk()->assertJsonPath('results.0.status', 'accepted');

    // Archived, its name is free again.
    $again = rxListRow($fixture, ['name' => 'ضغط']);
    pushOps($token, [rxListOp($again)])->assertOk()->assertJsonPath('results.0.status', 'accepted');
    expect($this->fx()->table('sync_ledger')->where('entity', 'prescription_templates')->count())->toBe(4);
});

test('another practitioner keeps a list of the same name', function () {
    $fixture = rxListFixture();
    $other = ['credential' => $fixture['credential'], 'practitionerId' => $this->makePractitioner($fixture['credential']['orgId'], $this->makeSpecialtyTemplate(null), 'سارة')];

    pushOps($fixture['credential']['token'], [rxListOp(rxListRow($fixture)), rxListOp(rxListRow($other))])->assertOk()
        ->assertJson(['results' => [['status' => 'accepted'], ['status' => 'accepted']]]);
});

// --- Refusals leave no row ----------------------------------------------------

test('an ill-formed saved list is refused as prescription_template_invalid and writes nothing', function (Closure $change) {
    $fixture = rxListFixture();
    $row = $change(rxListRow($fixture));

    pushOps($fixture['credential']['token'], [rxListOp($row)])->assertOk()
        ->assertJson(['results' => [['status' => 'rejected', 'reason' => 'prescription_template_invalid']]]);
    expect(storedRxList($row['id']))->toBeNull();
    expect($this->fx()->table('sync_ledger')->where('entity_id', $row['id'])->exists())->toBeFalse();
})->with([
    'no name' => [fn (array $row) => array_merge($row, ['name' => '  '])],
    'a name over 80 characters' => [fn (array $row) => array_merge($row, ['name' => str_repeat('ض', 81)])],
    'no items' => [fn (array $row) => array_merge($row, ['items' => []])],
    'more than 20 items' => [fn (array $row) => array_merge($row, ['items' => array_fill(0, 21, rxListItem())])],
    'items not a list' => [fn (array $row) => array_merge($row, ['items' => ['first' => rxListItem()]])],
    'an item without instructions' => [fn (array $row) => array_merge($row, ['items' => [rxListItem(['instructions' => ''])]])],
    'an item without a name' => [fn (array $row) => array_merge($row, ['items' => [rxListItem(['name' => null])]])],
    'an unknown key' => [fn (array $row) => array_merge($row, ['items' => [rxListItem(['dose_mg' => 5])]])],
    'no days' => [fn (array $row) => array_merge($row, ['items' => [rxListItem(['duration_days' => 0])]])],
    'more than 730 days' => [fn (array $row) => array_merge($row, ['items' => [rxListItem(['duration_days' => 731])]])],
    'days as text' => [fn (array $row) => array_merge($row, ['items' => [rxListItem(['duration_days' => '30'])]])],
    'ongoing with days' => [fn (array $row) => array_merge($row, ['items' => [rxListItem(['is_ongoing' => true])]])],
    'ongoing not a boolean' => [fn (array $row) => array_merge($row, ['items' => [rxListItem(['is_ongoing' => 'no', 'duration_days' => null])]])],
    'archived at no time' => [fn (array $row) => array_merge($row, ['archived_at' => 'soon'])],
]);

test('a saved list is never deleted, and its practitioner, creator and time never change', function () {
    $fixture = rxListFixture();
    $token = $fixture['credential']['token'];
    $row = rxListRow($fixture);
    pushOps($token, [rxListOp($row)])->assertOk()->assertJsonPath('results.0.status', 'accepted');

    pushOps($token, [rxListOp($row, 'delete', 1)])->assertOk()
        ->assertJson(['results' => [['status' => 'rejected', 'reason' => 'prescription_template_immutable']]]);
    $other = $this->makePractitioner($fixture['credential']['orgId'], $this->makeSpecialtyTemplate(null), 'سارة');
    pushOps($token, [rxListOp(array_merge($row, ['practitioner_id' => $other]), 'update', 1)])->assertOk()
        ->assertJson(['results' => [['status' => 'rejected', 'reason' => 'column_not_writable']]]);
    pushOps($token, [rxListOp(array_merge($row, ['created_at' => '2026-12-21T10:00:00+02:00']), 'update', 1)])->assertOk()
        ->assertJson(['results' => [['status' => 'rejected', 'reason' => 'column_not_writable']]]);
    expect(storedRxList($row['id']))->toMatchArray(['rev' => 1, 'practitioner_id' => $fixture['practitionerId']]);
});

test('the creator must be a member of the clinic', function () {
    $fixture = rxListFixture();
    $row = rxListRow($fixture, ['created_by' => makeAuthenticatedDevice()['membershipId']]);

    pushOps($fixture['credential']['token'], [rxListOp($row)])->assertOk()->assertJsonPath('results.0.reason', 'actor_not_in_org');
    expect(storedRxList($row['id']))->toBeNull();
});

// --- Another clinic, another doctor's scope -----------------------------------

test('another clinic can neither write this clinic\'s saved list nor read one', function () {
    $fixture = rxListFixture();
    $row = rxListRow($fixture);
    pushOps($fixture['credential']['token'], [rxListOp($row)])->assertOk()->assertJsonPath('results.0.status', 'accepted');

    $other = makeAuthenticatedDevice();
    $this->cleanupFirst(fn () => forgetRxLists($other['orgId']));
    pushOps($other['token'], [rxListOp(rxListRow($fixture, ['created_by' => $other['membershipId']]))])->assertOk()
        ->assertJsonPath('results.0.reason', 'org_mismatch');
    // Naming its own clinic with this clinic's practitioner: the key is bound to the organization.
    $borrowed = rxListRow($fixture, ['org_id' => $other['orgId'], 'created_by' => $other['membershipId']]);
    pushOps($other['token'], [rxListOp($borrowed)])->assertOk()->assertJsonPath('results.0.status', 'failed');
    expect(storedRxList($borrowed['id']))->toBeNull();
    pushOps($other['token'], [rxListOp(array_merge($row, ['org_id' => $other['orgId'], 'name' => 'مسروقة', 'created_by' => $other['membershipId']]), 'update', 1)])->assertOk()
        ->assertJsonPath('results.0.reason', 'conflict_stale_rev');
    expect(storedRxList($row['id'])['name'])->toBe('ضغط: أول شهر');

    $pulled = collect($this->withToken($other['token'])->getJson('/api/sync/pull?cursor=0')->assertOk()->json('rows'));
    expect($pulled->where('entity', 'prescription_templates')->all())->toBe([]);
});

test('a member limited to other doctors neither reads nor changes this doctor\'s list', function () {
    $fixture = rxListFixture();
    $row = rxListRow($fixture);
    pushOps($fixture['credential']['token'], [rxListOp($row)])->assertOk()->assertJsonPath('results.0.status', 'accepted');

    $orgId = $fixture['credential']['orgId'];
    $otherDoctor = $this->makePractitioner($orgId, $this->makeSpecialtyTemplate(null), 'سارة');
    $scoped = $this->makeMembership($this->makeUser('scoped'), $orgId, ['role' => 'practitioner', 'practitioner_id' => $otherDoctor, 'practitioner_scope' => 'self']);
    $device = $this->makeDevice($orgId, $fixture['credential']['locationId'], $scoped);
    $token = (new App\Models\Device(['id' => $device]))->createToken('scoped', ['membership:'.$scoped])->plainTextToken;

    pushOps($token, [rxListOp(array_merge($row, ['name' => 'غيرتها']), 'update', 1)])->assertOk()
        ->assertJsonPath('results.0.reason', 'conflict_stale_rev');
    expect(storedRxList($row['id'])['name'])->toBe('ضغط: أول شهر');
    $pulled = collect($this->withToken($token)->getJson('/api/sync/pull?cursor=0')->assertOk()->json('rows'))
        ->where('entity', 'prescription_templates');
    expect($pulled->pluck('payload')->filter()->all())->toBe([]);
});

// --- Who: enforced and unenforced clinics --------------------------------------

test('in an enforced clinic only the practitioner a list belongs to writes it', function () {
    $org = IdentityHarness::org(enforced: true);
    $this->cleanupFirst(fn () => forgetRxLists($org['orgId']));
    $specialty = $this->makeSpecialtyTemplate(null);
    $practitioner = $this->makePractitioner($org['orgId'], $specialty);
    $otherPractitioner = $this->makePractitioner($org['orgId'], $specialty, 'دكتور تاني');
    $doctor = IdentityHarness::member($org, 'practitioner', [], overrides: ['practitioner_id' => $practitioner]);
    $otherDoctor = IdentityHarness::member($org, 'practitioner', [], overrides: ['practitioner_id' => $otherPractitioner]);
    $desk = IdentityHarness::member($org, 'assistant', []);
    $credentials = [];
    foreach ([$doctor, $otherDoctor, $desk, $org['ownerId']] as $member) {
        $credentials[$member] = IdentityHarness::credential($org, $member);
    }
    $send = function (string $membership, array $row, string $action, ?int $rev = null) use ($org, $credentials) {
        $op = ['op_id' => (string) Str::uuid(), 'entity' => 'prescription_templates', 'entity_id' => $row['id'], 'action' => $action,
            'payload' => $row, 'created_at' => now()->toIso8601String()];
        if ($rev !== null) {
            $op['base_rev'] = $rev;
        }

        return IdentityHarness::send($org, 'POST', '/api/sync/push',
            ['ops' => [IdentityHarness::signOp($org, $op, $credentials[$membership])]])->assertOk();
    };
    $row = rxListRow(['credential' => ['orgId' => $org['orgId'], 'membershipId' => $doctor], 'practitionerId' => $practitioner]);

    foreach ([$otherDoctor, $desk, $org['ownerId']] as $member) {
        $send($member, array_merge($row, ['created_by' => $member]), 'create')->assertJsonPath('results.0.reason', 'permission_denied');
    }
    $send($doctor, array_merge($row, ['created_by' => $desk]), 'create')->assertJsonPath('results.0.reason', 'actor_mismatch');
    expect(storedRxList($row['id']))->toBeNull();

    $send($doctor, $row, 'create')->assertJsonPath('results.0.status', 'accepted');
    // Under the creator's own claim it is the person who is refused; under its own, the list's practitioner rule.
    $send($otherDoctor, array_merge($row, ['name' => 'غيرتها']), 'update', 1)->assertJsonPath('results.0.reason', 'actor_mismatch');
    $send($otherDoctor, array_merge($row, ['name' => 'غيرتها', 'created_by' => $otherDoctor]), 'update', 1)
        ->assertJsonPath('results.0.reason', 'permission_denied');
    $send($doctor, array_merge($row, ['name' => 'ضغط']), 'update', 1)->assertJsonPath('results.0.status', 'accepted');
    expect(storedRxList($row['id'])['name'])->toBe('ضغط');
});

test('in an unenforced clinic the server leaves who writes a list to the device', function () {
    $credential = makeAuthenticatedDevice(['role' => 'assistant']);
    $fixture = rxListFixture($credential);

    pushOps($credential['token'], [rxListOp(rxListRow($fixture))])->assertOk()->assertJsonPath('results.0.status', 'accepted');
});

// --- A drug line's number of days -------------------------------------------------

test('a drug line keeps its days and its ongoing mark, bounded; a device from before them leaves the defaults', function () {
    $fixture = prescriptionFixture();
    $credential = $fixture['credential'];
    $prescription = prescriptionOp($credential, $fixture, 1, 1);
    pushOps($credential['token'], [$prescription])->assertOk()->assertJsonPath('results.0.status', 'accepted');
    $this->cleanupFirst(fn () => forgetPrescriptions($credential['orgId']));

    $week = prescriptionItemOp($prescription['entity_id'], ['payload' => ['duration_days' => 7, 'is_ongoing' => false]]);
    $ongoing = prescriptionItemOp($prescription['entity_id'], ['payload' => ['duration' => 'مستمر', 'duration_days' => null, 'is_ongoing' => true, 'position' => 2]]);
    $old = prescriptionItemOp($prescription['entity_id'], ['payload' => ['position' => 3]]);
    pushOps($credential['token'], [$week, $ongoing, $old])->assertOk()
        ->assertJson(['results' => [['status' => 'accepted'], ['status' => 'accepted'], ['status' => 'accepted']]]);
    $stored = fn (array $op) => (array) $this->fx()->table('prescription_items')->where('id', $op['entity_id'])->first();
    expect($stored($week))->toMatchArray(['duration_days' => 7, 'is_ongoing' => false]);
    expect($stored($ongoing))->toMatchArray(['duration_days' => null, 'is_ongoing' => true]);
    expect($stored($old))->toMatchArray(['duration_days' => null, 'is_ongoing' => false]);

    foreach ([['duration_days' => 0], ['duration_days' => 731], ['duration_days' => 7, 'is_ongoing' => true], ['is_ongoing' => 'yes']] as $bad) {
        $item = prescriptionItemOp($prescription['entity_id'], ['payload' => $bad + ['position' => 9]]);
        pushOps($credential['token'], [$item])->assertOk()->assertJsonPath('results.0.reason', 'prescription_item_invalid');
        expect($this->fx()->table('prescription_items')->where('id', $item['entity_id'])->exists())->toBeFalse();
    }
    // An update marking a dated line ongoing must clear its days.
    $update = prescriptionItemOp($prescription['entity_id'], ['entity_id' => $week['entity_id'], 'action' => 'update', 'base_rev' => 1,
        'payload' => ['is_ongoing' => true]]);
    pushOps($credential['token'], [$update])->assertOk()->assertJsonPath('results.0.reason', 'prescription_item_invalid');
});

// --- The bootstrap ------------------------------------------------------------------

test('the bootstrap sends the clinic\'s active lists only', function () {
    $fixture = rxListFixture();
    $credential = $fixture['credential'];
    $active = rxListRow($fixture);
    $archived = rxListRow($fixture, ['name' => 'قديمة', 'archived_at' => now()->toIso8601String()]);
    foreach ([$active, $archived] as $row) {
        $this->fx()->table('prescription_templates')->insert(array_merge($row, ['items' => json_encode($row['items']), 'rev' => 1]));
    }
    $foreign = rxListFixture(makeAuthenticatedDevice());
    $foreignRow = rxListRow($foreign);
    $this->fx()->table('prescription_templates')->insert(array_merge($foreignRow, ['items' => json_encode($foreignRow['items']), 'rev' => 1]));

    $sent = collect(drainBootstrap($credential['token']))->where('entity', 'prescription_templates');
    expect($sent->pluck('entity_id')->all())->toBe([$active['id']]);
    expect($sent->first()['payload']['items'])->toEqual($active['items']);
    bootstrapPull($credential['token'], '13:')->assertOk();
    // Stage 14 (clinical profiles) came after it; the cursor past the last stage is refused.
    bootstrapPull($credential['token'], '18:')->assertStatus(422);
});

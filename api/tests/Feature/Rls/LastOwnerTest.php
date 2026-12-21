<?php

use Illuminate\Support\Str;

/**
 * A clinic always keeps an active owner (local audit plan 3.2). The app
 * refuses to deactivate or demote the last one; a sync op that would do it
 * anyway is refused by the server too (last_owner), and nothing changes.
 */
function lastOwnerOp(array $row, array $changes): array
{
    return [
        'op_id' => (string) Str::uuid(), 'entity' => 'memberships', 'entity_id' => $row['id'], 'action' => 'update',
        'payload' => array_diff_key(array_merge($row, $changes), ['username' => true, 'permissions' => true]),
        'created_at' => now()->toIso8601String(), 'base_rev' => (int) $row['rev'],
    ];
}

test('the last active owner cannot be deactivated or demoted by sync', function (array $changes) {
    $credential = makeAuthenticatedDevice();
    $owner = (array) $this->fx()->table('memberships')->where('id', $credential['membershipId'])->first();
    $op = lastOwnerOp($owner, $changes);

    pushOps($credential['token'], [$op])->assertOk()
        ->assertJson(['results' => [['op_id' => $op['op_id'], 'status' => 'rejected', 'reason' => 'last_owner']]]);

    $stored = $this->fx()->table('memberships')->where('id', $owner['id'])->first();
    expect([$stored->role, $stored->is_active, (int) $stored->rev])->toBe(['owner', true, (int) $owner['rev']]);
})->with([
    'deactivated' => [['is_active' => false]],
    'demoted' => [['role' => 'assistant']],
]);

test('an owner can be deactivated while another active owner remains', function () {
    $credential = makeAuthenticatedDevice();
    $other = $this->makeMembership($this->makeUser('second owner', $credential['orgId']), $credential['orgId'], ['role' => 'owner']);
    $row = (array) $this->fx()->table('memberships')->where('id', $other)->first();
    $op = lastOwnerOp($row, ['is_active' => false]);

    pushOps($credential['token'], [$op])->assertOk()->assertJson(['results' => [['op_id' => $op['op_id'], 'status' => 'accepted']]]);

    $this->fx()->table('audit_log')->where('entity_id', $other)->delete();
    $this->fx()->table('sync_ledger')->where('op_id', $op['op_id'])->delete();
});

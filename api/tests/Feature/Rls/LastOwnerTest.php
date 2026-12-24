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

test('an inactive second owner does not count: the last active owner still cannot be deactivated', function () {
    $credential = makeAuthenticatedDevice();
    $this->makeMembership($this->makeUser('former owner', $credential['orgId']), $credential['orgId'], ['role' => 'owner', 'is_active' => false]);
    $owner = (array) $this->fx()->table('memberships')->where('id', $credential['membershipId'])->first();
    $op = lastOwnerOp($owner, ['is_active' => false]);

    pushOps($credential['token'], [$op])->assertOk()
        ->assertJson(['results' => [['op_id' => $op['op_id'], 'status' => 'rejected', 'reason' => 'last_owner']]]);
});

test('two owners deactivated in one push: the first goes, the second is the last and stays', function () {
    $credential = makeAuthenticatedDevice();
    $other = $this->makeMembership($this->makeUser('second owner', $credential['orgId']), $credential['orgId'], ['role' => 'owner']);
    $first = lastOwnerOp((array) $this->fx()->table('memberships')->where('id', $other)->first(), ['is_active' => false]);
    $second = lastOwnerOp((array) $this->fx()->table('memberships')->where('id', $credential['membershipId'])->first(), ['is_active' => false]);

    $results = pushOps($credential['token'], [$first, $second])->assertOk()->json('results');

    expect([$results[0]['status'], $results[1]['status'], $results[1]['reason'] ?? null])->toBe(['accepted', 'rejected', 'last_owner']);
    expect($this->fx()->table('memberships')->where('org_id', $credential['orgId'])->where('role', 'owner')->where('is_active', true)->pluck('id')->all())
        ->toBe([$credential['membershipId']]);
    $this->fx()->table('audit_log')->where('entity_id', $other)->delete();
    $this->fx()->table('sync_ledger')->where('op_id', $first['op_id'])->delete();
});

test('on an enforced clinic the last owner, signing the op themselves, still cannot deactivate themselves', function () {
    $org = \Tests\Support\IdentityHarness::org(enforced: true);
    $credential = \Tests\Support\IdentityHarness::credential($org, $org['ownerId']);
    $owner = (array) $this->fx()->table('memberships')->where('id', $org['ownerId'])->first();
    $op = lastOwnerOp($owner, ['is_active' => false]);

    $result = \Tests\Support\IdentityHarness::send($org, 'POST', '/api/sync/push',
        ['ops' => [\Tests\Support\IdentityHarness::signOp($org, $op, $credential)]])->assertOk()->json('results.0');

    expect($result)->toMatchArray(['op_id' => $op['op_id'], 'status' => 'rejected', 'reason' => 'last_owner']);
    $stored = $this->fx()->table('memberships')->where('id', $owner['id'])->first();
    expect([$stored->role, $stored->is_active, (int) $stored->rev])->toBe(['owner', true, (int) $owner['rev']]);
});

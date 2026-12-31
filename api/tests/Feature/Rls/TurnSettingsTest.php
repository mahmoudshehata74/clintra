<?php

use Illuminate\Support\Str;

/**
 * A branch's live turn settings (TURN.md, part 3; screen 35): migration
 * 000103's turn_settings and SyncOpApplier's turn settings rule.
 */
function turnSettingsOp(array $credential, array $overrides = [], string $action = 'create', ?int $baseRev = null): array
{
    $id = $overrides['id'] ?? (string) Str::uuid();
    $op = ['op_id' => (string) Str::uuid(), 'entity' => 'turn_settings', 'entity_id' => $id, 'action' => $action,
        'payload' => $action === 'delete' ? null : array_merge(['id' => $id, 'org_id' => $credential['orgId'], 'location_id' => $credential['locationId'],
            'enabled' => true, 'near_at' => 3, 'updated_by' => $credential['membershipId'], 'updated_at' => now()->toIso8601String()], $overrides),
        'created_at' => now()->toIso8601String()];
    if ($baseRev !== null) {
        $op['base_rev'] = $baseRev;
    }

    return $op;
}

function turnSettingsCleanup(string $orgId): void
{
    test()->cleanupFirst(function () use ($orgId) {
        test()->fx()->table('sync_ledger')->where('org_id', $orgId)->where('entity', 'turn_settings')->delete();
        test()->fx()->table('audit_log')->where('org_id', $orgId)->where('entity', 'turn_settings')->delete();
        test()->fx()->table('turn_settings')->where('org_id', $orgId)->delete();
    });
}

test('the owner sets a branch\'s turn: one row per branch, changed and pulled, never deleted', function () {
    $credential = makeAuthenticatedDevice(['role' => 'owner']);
    turnSettingsCleanup($credential['orgId']);
    $op = turnSettingsOp($credential);

    pushOps($credential['token'], [$op])->assertOk()->assertJsonPath('results.0.status', 'accepted');
    pushOps($credential['token'], [turnSettingsOp($credential, ['id' => $op['entity_id'], 'enabled' => false, 'near_at' => 2], 'update', 1)])
        ->assertOk()->assertJsonPath('results.0.status', 'accepted');
    expect((array) $this->fx()->table('turn_settings')->where('id', $op['entity_id'])->first(['enabled', 'near_at']))->toBe(['enabled' => false, 'near_at' => 2]);
    pushOps($credential['token'], [turnSettingsOp($credential, ['id' => $op['entity_id']], 'delete', 2)])->assertOk()
        ->assertJsonPath('results.0.reason', 'turn_settings_immutable');
    pushOps($credential['token'], [turnSettingsOp($credential)])->assertOk()->assertJsonPath('results.0.status', 'rejected');
    $rows = collect($this->withToken($credential['token'])->getJson('/api/sync/pull')->assertOk()->json('rows'))->where('entity', 'turn_settings');
    expect($rows)->toHaveCount(2);
});

test('a branch\'s row says 4 ahead unless set otherwise', function () {
    $credential = makeAuthenticatedDevice(['role' => 'owner']);
    turnSettingsCleanup($credential['orgId']);
    $id = (string) Str::uuid();

    $this->fx()->table('turn_settings')->insert(['id' => $id, 'org_id' => $credential['orgId'], 'location_id' => $credential['locationId'],
        'enabled' => true, 'updated_by' => $credential['membershipId'], 'updated_at' => now()->toIso8601String()]);
    expect($this->fx()->table('turn_settings')->where('id', $id)->value('near_at'))->toBe(4);
});

test('only an owner sets it, a near setting is 1 to 4, and the branch is the clinic\'s own', function (Closure $change, string $reason) {
    $credential = makeAuthenticatedDevice(['role' => 'owner']);
    turnSettingsCleanup($credential['orgId']);

    pushOps($credential['token'], [turnSettingsOp($credential, $change($credential))])->assertOk()->assertJsonPath('results.0.reason', $reason);
    expect($this->fx()->table('turn_settings')->where('org_id', $credential['orgId'])->count())->toBe(0);
})->with([
    'an assistant' => [fn (array $c) => ['updated_by' => test()->makeMembership(test()->makeUser(), $c['orgId'], ['role' => 'assistant'])], 'permission_denied'],
    'near at 5' => [fn () => ['near_at' => 5], 'turn_settings_invalid'],
    'near at 0' => [fn () => ['near_at' => 0], 'turn_settings_invalid'],
    'not a boolean' => [fn () => ['enabled' => 'yes'], 'turn_settings_invalid'],
    'another clinic\'s branch' => [fn () => ['location_id' => makeAuthenticatedDevice()['locationId']], 'turn_settings_invalid'],
]);

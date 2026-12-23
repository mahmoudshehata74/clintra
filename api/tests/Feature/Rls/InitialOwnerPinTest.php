<?php

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use App\Models\Device;
use Tests\Support\IdentityHarness;

function initialPinPayload(array $changes = []): array
{
    return array_merge([
        'pin_hash' => str_repeat('a', 64),
        'pin_salt' => str_repeat('b', 32),
        'audit_id' => (string) Str::uuid(),
    ], $changes);
}

function callInitialPin(string $memberId, array $payload): array
{
    return test()->withMembership(test()->asApp(), $memberId, function ($db) use ($payload) {
        $row = $db->selectOne('SELECT set_initial_owner_pin(?::jsonb) AS result', [json_encode($payload, JSON_THROW_ON_ERROR)]);

        return json_decode($row->result, true, flags: JSON_THROW_ON_ERROR);
    });
}

/** A live clinic device of $org that registered with one of its device codes, made $minutesAgo. */
function deviceWithUsedCode(string $org, string $location, string $owner, int $minutesAgo = 60): string
{
    $device = test()->makeDevice($org, $location, $owner);
    $at = now()->subMinutes($minutesAgo);
    test()->makeActivationCode($org, $location, \App\Support\ActivationCode::generate(), [
        'created_at' => $at, 'used_at' => $at, 'used_by_device_id' => $device,
    ]);

    return $device;
}

function initialPinRefusal(string $memberId, array $payload): string
{
    try {
        callInitialPin($memberId, $payload);
    } catch (QueryException $e) {
        return (string) $e->getCode();
    }

    return 'accepted';
}

test('owner sets an initial PIN once with a redacted audit row and a pullable ledger row', function () {
    $org = $this->makeOrganization();
    $owner = $this->makeMembership($this->makeUser(), $org, ['role' => 'owner', 'pin_hash' => null, 'pin_salt' => null]);
    $device = deviceWithUsedCode($org, $this->makeLocation($org), $owner);
    $payload = initialPinPayload(['device_id' => $device]);
    $this->cleanupFirst(fn () => $this->fx()->table('sync_ledger')->where('org_id', $org)->delete());
    $this->cleanupFirst(fn () => $this->fx()->table('audit_log')->where('org_id', $org)->delete());

    $row = callInitialPin($owner, $payload);
    expect($row['id'])->toBe($owner);
    expect($row['pin_hash'])->toBe($payload['pin_hash']);
    $stored = $this->fx()->table('memberships')->where('id', $owner)->first();
    expect($stored->pin_hash)->toBe($payload['pin_hash']);
    expect($stored->pin_salt)->toBe($payload['pin_salt']);
    $audit = $this->fx()->table('audit_log')->where('id', $payload['audit_id'])->first();
    expect($audit->after)->toBe('{"pin_set": true}');
    expect($audit->before)->toBeNull();
    expect($audit->after)->not->toContain($payload['pin_hash']);
    $ledger = $this->fx()->table('sync_ledger')->where('entity_id', $owner)->where('entity', 'memberships')->first();
    expect($ledger)->not->toBeNull();
    expect($ledger->rev)->toBe($stored->rev);

    try {
        callInitialPin($owner, initialPinPayload(['device_id' => $device]));
        test()->fail('second call should refuse');
    } catch (QueryException $e) {
        expect($e->getCode())->toBe('CL409');
    }
});

test('initial PIN refuses non-owner and cannot change another organization', function () {
    $org = $this->makeOrganization();
    $other = $this->makeOrganization();
    $assistant = $this->makeMembership($this->makeUser(), $org);
    $owner = $this->makeMembership($this->makeUser(), $other, ['role' => 'owner', 'pin_hash' => null, 'pin_salt' => null]);

    $device = deviceWithUsedCode($other, $this->makeLocation($other), $owner);

    try {
        callInitialPin($assistant, initialPinPayload(['device_id' => $device]));
        test()->fail('non-owner should refuse');
    } catch (QueryException $e) {
        expect($e->getCode())->toBe('CL403');
    }
    $this->cleanupFirst(fn () => $this->fx()->table('sync_ledger')->where('org_id', $other)->delete());
    $this->cleanupFirst(fn () => $this->fx()->table('audit_log')->where('org_id', $other)->delete());
    callInitialPin($owner, initialPinPayload(['device_id' => $device]));
    expect($this->fx()->table('memberships')->where('id', $assistant)->value('pin_hash'))->toBe('test-hash');
});

test('initial PIN rejects malformed hashes and the database checks reject a staff member without a PIN', function () {
    $org = $this->makeOrganization();
    $owner = $this->makeMembership($this->makeUser(), $org, ['role' => 'owner', 'pin_hash' => null, 'pin_salt' => null]);
    $device = deviceWithUsedCode($org, $this->makeLocation($org), $owner);
    foreach ([['pin_hash' => 'not-a-hash'], ['pin_salt' => str_repeat('A', 32)], ['device_id' => 'not-a-uuid'], ['device_id' => null]] as $bad) {
        try {
            callInitialPin($owner, initialPinPayload(['device_id' => $device, ...$bad]));
            test()->fail('invalid hash should refuse');
        } catch (QueryException $e) {
            expect($e->getCode())->toBe('22023');
        }
    }

    $staff = $this->makeMembership($this->makeUser(), $org);
    foreach ([['pin_hash' => null, 'pin_salt' => null], ['pin_hash' => null]] as $bad) {
        try {
            $this->fx()->table('memberships')->where('id', $staff)->update($bad);
            test()->fail('staff PIN check should refuse');
        } catch (QueryException $e) {
            expect($e->getCode())->toBe('23514');
        }
    }
});

test('initial PIN rollback refuses while any owner still has no PIN', function () {
    $org = $this->makeOrganization();
    $this->makeMembership($this->makeUser(), $org, ['role' => 'owner', 'pin_hash' => null, 'pin_salt' => null]);
    $migration = require database_path('migrations/2026_09_12_000066_initial_owner_pin.php');
    $previousConnection = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_owner');
    try {
        $migration->down();
        test()->fail('rollback should refuse a null owner PIN');
    } catch (QueryException $e) {
        expect($e->getCode())->toBe('55000');
        expect($e->getMessage())->toContain('every membership has a PIN');
    } finally {
        DB::setDefaultConnection($previousConnection);
    }
});

test('first owner PIN endpoint writes once and a second device pulls its hash for offline unlock', function () {
    $org = $this->makeOrganization();
    $location = $this->makeLocation($org);
    $owner = $this->makeMembership($this->makeUser(), $org, ['role' => 'owner', 'pin_hash' => null, 'pin_salt' => null]);
    $first = deviceWithUsedCode($org, $location, $owner, 60);
    $second = deviceWithUsedCode($org, $location, $owner, 30);
    $firstToken = (new Device(['id' => $first]))->createToken('first', ['membership:'.$owner])->plainTextToken;
    $secondToken = (new Device(['id' => $second]))->createToken('second', ['membership:'.$owner])->plainTextToken;
    $this->cleanupFirst(function () use ($org, $first, $second) {
        $this->fx()->table('sync_ledger')->where('org_id', $org)->delete();
        $this->fx()->table('audit_log')->where('org_id', $org)->delete();
        $this->asOwner()->table('personal_access_tokens')->whereIn('tokenable_id', [$first, $second])->delete();
    });

    $payload = ['pin_hash' => str_repeat('c', 64), 'pin_salt' => str_repeat('d', 32)];
    $this->withToken($secondToken)->postJson('/api/auth/initial-pin', $payload)->assertNotFound()
        ->assertJsonPath('error', 'not_found');
    expect($this->fx()->table('memberships')->where('id', $owner)->value('pin_hash'))->toBeNull();
    $this->withToken($firstToken)->postJson('/api/auth/initial-pin', $payload)->assertOk()
        ->assertJsonPath('membership.pin_hash', $payload['pin_hash']);
    $pull = $this->withToken($secondToken)->getJson('/api/sync/pull')->assertOk()->json('rows');
    $membershipRow = collect($pull)->first(fn ($row) => $row['entity'] === 'memberships' && $row['entity_id'] === $owner);
    expect($membershipRow['payload']['pin_hash'])->toBe($payload['pin_hash']);
    expect($membershipRow['payload']['pin_salt'])->toBe($payload['pin_salt']);
    $this->withToken($firstToken)->postJson('/api/auth/initial-pin', $payload)->assertStatus(409)
        ->assertJsonPath('error', 'pin_already_set');
});

test('only the live clinic device that used the earliest used device code sets the first owner PIN', function () {
    $org = $this->makeOrganization();
    $location = $this->makeLocation($org);
    $owner = $this->makeMembership($this->makeUser(), $org, ['role' => 'owner', 'pin_hash' => null, 'pin_salt' => null]);
    $this->cleanupFirst(fn () => $this->fx()->table('sync_ledger')->where('org_id', $org)->delete());
    $this->cleanupFirst(fn () => $this->fx()->table('audit_log')->where('org_id', $org)->delete());
    // The provisioning code expired unused; a recovery code was used earlier than any device code.
    $this->makeActivationCode($org, $location, \App\Support\ActivationCode::generate(), ['created_at' => now()->subDays(9), 'expires_at' => now()->subDays(6)]);
    $later = deviceWithUsedCode($org, $location, $owner, 30);
    $recovery = $this->makeActivationCode($org, $location, \App\Support\ActivationCode::generate(), [
        'created_at' => now()->subHours(5), 'used_at' => now()->subHours(5), 'used_by_device_id' => $later,
    ]);
    $this->fx()->table('activation_codes')->where('id', $recovery)->update(['purpose' => 'owner_recovery']);
    $first = deviceWithUsedCode($org, $location, $owner, 60);
    $noCode = $this->makeDevice($org, $location, $owner);
    $other = $this->makeOrganization();
    $foreign = deviceWithUsedCode($other, $this->makeLocation($other), $this->makeMembership($this->makeUser(), $other), 600);

    foreach ([$later, $noCode, $foreign, (string) Str::uuid()] as $device) {
        expect(initialPinRefusal($owner, initialPinPayload(['device_id' => $device])))->toBe('CL403');
    }
    $this->fx()->table('device')->where('id', $first)->update(['revoked_at' => now()->toIso8601String()]);
    expect(initialPinRefusal($owner, initialPinPayload(['device_id' => $first])))->toBe('CL403');
    $this->fx()->table('device')->where('id', $first)->update(['revoked_at' => null]);
    expect(initialPinRefusal($owner, initialPinPayload(['device_id' => $first])))->toBe('accepted');
});

test('an enforced clinic refuses the legacy first owner PIN even from its first device', function () {
    $org = $this->makeOrganization();
    $location = $this->makeLocation($org);
    $owner = $this->makeMembership($this->makeUser(), $org, ['role' => 'owner', 'pin_hash' => null, 'pin_salt' => null]);
    $first = deviceWithUsedCode($org, $location, $owner);
    $this->cleanupFirst(fn () => $this->fx()->table('sync_ledger')->where('org_id', $org)->delete());
    $this->cleanupFirst(fn () => $this->fx()->table('audit_log')->where('org_id', $org)->delete());
    // Enforced from provisioning: the owner chooses a PIN with their account (auth_set_first_owner_account).
    $this->fx()->table('organizations')->where('id', $org)->update(['identity_enforced_at' => now()->toIso8601String()]);

    expect(initialPinRefusal($owner, initialPinPayload(['device_id' => $first])))->toBe('CL403');
    expect($this->fx()->table('memberships')->where('id', $owner)->value('pin_hash'))->toBeNull();
    expect($this->fx()->table('audit_log')->where('org_id', $org)->exists())->toBeFalse();

    $this->fx()->table('organizations')->where('id', $org)->update(['identity_enforced_at' => null]);
    expect(initialPinRefusal($owner, initialPinPayload(['device_id' => $first])))->toBe('accepted');
});

test('enforced device registration distinguishes the pending owner PIN from redacted staff PINs', function () {
    $org = IdentityHarness::org(enforced: true);
    $assistant = IdentityHarness::member($org, 'assistant', []);
    $this->fx()->table('memberships')->where('id', $org['ownerId'])->update(['pin_hash' => null, 'pin_salt' => null]);
    $code = \App\Support\ActivationCode::generate();
    $this->makeActivationCode($org['orgId'], $org['locationId'], $code);
    $deviceId = (string) Str::uuid();
    $registration = $this->postJson('/api/devices/register', [
        'activation_code' => $code, 'phone' => $org['ownerPhone'], 'device_id' => $deviceId,
    ])->assertOk();
    $this->track('device', $deviceId);
    $this->cleanupFirst(fn () => $this->fx()->table('personal_access_tokens')->where('tokenable_id', $deviceId)->delete());
    $members = collect($registration->json('memberships'))->keyBy('id');
    expect($members[$org['ownerId']])->toHaveKeys(['pin_hash', 'pin_salt']);
    expect($members[$org['ownerId']]['pin_hash'])->toBeNull()->and($members[$org['ownerId']]['pin_salt'])->toBeNull();
    expect($members[$assistant])->not->toHaveKeys(['pin_hash', 'pin_salt']);
});

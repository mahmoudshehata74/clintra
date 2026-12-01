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

test('owner sets an initial PIN once with a redacted audit row and a pullable ledger row', function () {
    $org = $this->makeOrganization();
    $owner = $this->makeMembership($this->makeUser(), $org, ['role' => 'owner', 'pin_hash' => null, 'pin_salt' => null]);
    $payload = initialPinPayload();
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
        callInitialPin($owner, initialPinPayload());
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

    try {
        callInitialPin($assistant, initialPinPayload());
        test()->fail('non-owner should refuse');
    } catch (QueryException $e) {
        expect($e->getCode())->toBe('CL403');
    }
    $this->cleanupFirst(fn () => $this->fx()->table('sync_ledger')->where('org_id', $other)->delete());
    $this->cleanupFirst(fn () => $this->fx()->table('audit_log')->where('org_id', $other)->delete());
    callInitialPin($owner, initialPinPayload());
    expect($this->fx()->table('memberships')->where('id', $assistant)->value('pin_hash'))->toBe('test-hash');
});

test('initial PIN rejects malformed hashes and the database checks reject a staff member without a PIN', function () {
    $org = $this->makeOrganization();
    $owner = $this->makeMembership($this->makeUser(), $org, ['role' => 'owner', 'pin_hash' => null, 'pin_salt' => null]);
    foreach ([['pin_hash' => 'not-a-hash'], ['pin_salt' => str_repeat('A', 32)]] as $bad) {
        try {
            callInitialPin($owner, initialPinPayload($bad));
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
    $first = $this->makeDevice($org, $location, $owner);
    $second = $this->makeDevice($org, $location, $owner);
    $firstToken = (new Device(['id' => $first]))->createToken('first', ['membership:'.$owner])->plainTextToken;
    $secondToken = (new Device(['id' => $second]))->createToken('second', ['membership:'.$owner])->plainTextToken;
    $this->cleanupFirst(function () use ($org, $first, $second) {
        $this->fx()->table('sync_ledger')->where('org_id', $org)->delete();
        $this->fx()->table('audit_log')->where('org_id', $org)->delete();
        $this->asOwner()->table('personal_access_tokens')->whereIn('tokenable_id', [$first, $second])->delete();
    });

    $payload = ['pin_hash' => str_repeat('c', 64), 'pin_salt' => str_repeat('d', 32)];
    $this->withToken($firstToken)->postJson('/api/auth/initial-pin', $payload)->assertOk()
        ->assertJsonPath('membership.pin_hash', $payload['pin_hash']);
    $pull = $this->withToken($secondToken)->getJson('/api/sync/pull')->assertOk()->json('rows');
    $membershipRow = collect($pull)->first(fn ($row) => $row['entity'] === 'memberships' && $row['entity_id'] === $owner);
    expect($membershipRow['payload']['pin_hash'])->toBe($payload['pin_hash']);
    expect($membershipRow['payload']['pin_salt'])->toBe($payload['pin_salt']);
    $this->withToken($firstToken)->postJson('/api/auth/initial-pin', $payload)->assertStatus(409)
        ->assertJsonPath('error', 'pin_already_set');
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

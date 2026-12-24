<?php

use App\Models\Device;
use App\Support\ActivationCode;
use App\Support\Identity\RequestProof;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\Support\IdentityHarness;
use Tests\Support\TestKey;

/**
 * Authentication boundaries around the device token and the proofs
 * (docs/design-identity-permissions.md, 3.4 to 3.7): what a bare token
 * reaches before enforcement, the exact proof window and the nonce lifetime
 * that must cover it, proofs bound to one device, credential ids, owner
 * recovery on a disabled clinic, and the first owner PIN under two
 * concurrent connections.
 */

/** @return array<string, mixed> a patient create op of $org */
function boundaryPatientOp(array $org): array
{
    $id = (string) Str::uuid();

    return [
        'op_id' => (string) Str::uuid(), 'entity' => 'patients', 'entity_id' => $id, 'action' => 'create',
        'payload' => ['id' => $id, 'org_id' => $org['orgId'], 'full_name' => 'boundary patient', 'created_at' => '2026-12-01T08:00:00.000Z'],
        'created_at' => '2026-12-01T08:00:00.000Z',
    ];
}

test('a legacy organization: a copied token alone pulls, bootstraps, pushes, reads audit and adds staff', function () {
    // The baseline the 30-day rollout closes: no proof header is read.
    $org = IdentityHarness::org(enforced: false, bindDeviceKey: false);
    $copied = fn () => $this->flushHeaders()->withToken($org['token']);

    $copied()->getJson('/api/sync/pull')->assertOk();
    $copied()->getJson('/api/sync/bootstrap')->assertOk();
    $copied()->getJson('/api/audit/pull')->assertOk();
    $op = boundaryPatientOp($org);
    $copied()->postJson('/api/sync/push', ['ops' => [$op]])->assertOk()->assertJsonPath('results.0.status', 'accepted');
    expect($this->fx()->table('patients')->where('id', $op['entity_id'])->value('org_id'))->toBe($org['orgId']);
    $row = ['id' => (string) Str::uuid(), 'org_id' => $org['orgId'], 'location_id' => null, 'practitioner_id' => null,
        'actor_membership_id' => $org['ownerId'], 'entity' => 'patients', 'entity_id' => $op['entity_id'], 'action' => 'create',
        'before' => null, 'after' => ['id' => $op['entity_id'], 'org_id' => $org['orgId'], 'full_name' => 'boundary patient'],
        'at' => '2026-12-01T08:00:00.000Z'];
    $copied()->postJson('/api/audit/push', ['rows' => [$row]])->assertOk()->assertJsonPath('results.0.status', 'accepted');

    $staff = [
        'membership_id' => (string) Str::uuid(), 'user_id' => (string) Str::uuid(), 'display_name' => 'boundary staff',
        'phone' => '+2010'.random_int(10000000, 99999999), 'role' => 'assistant', 'location_scope' => 'all',
        'practitioner_scope' => 'all', 'practitioner_id' => null, 'pin_hash' => str_repeat('ab', 32),
        'pin_salt' => str_repeat('cd', 16), 'locations' => [], 'practitioners' => [],
    ];
    $copied()->postJson('/api/staff', $staff)->assertCreated();
    $this->adoptAddedStaff($staff['membership_id'], $staff['user_id']);

    // The identity endpoints are new and need the device proof once a key is bound.
    $bound = IdentityHarness::org(enforced: false);
    $this->flushHeaders()->withToken($bound['token'])->getJson('/api/auth/rollout')->assertUnauthorized();
});

test('the proof window is exactly five minutes either side of the server clock', function () {
    Carbon::setTestNow(Carbon::createFromTimestampMs(1_797_000_000_250));
    $org = IdentityHarness::org(enforced: true);
    $uri = '/api/sync/pull';
    $at = fn (int $offsetMs) => IdentityHarness::send($org, 'GET', $uri, headers: [
        'X-Clintra-Device-Proof' => IdentityHarness::deviceProof($org['deviceKey'], 'GET', $uri, '[]', now()->getTimestampMs() + $offsetMs),
    ]);

    $at(RequestProof::WINDOW_MS)->assertOk();
    $at(-RequestProof::WINDOW_MS)->assertOk();
    $at(RequestProof::WINDOW_MS + 1)->assertUnauthorized();
    $at(-RequestProof::WINDOW_MS - 1)->assertUnauthorized();
});

test('a spent nonce stays spent for as long as its proof is inside the window', function () {
    // First use at x.9 s; the proof is dated at the far edge of the window,
    // so it stays acceptable until first use + 10 minutes (and 0.9 s).
    Carbon::setTestNow(Carbon::createFromTimestampMs(1_797_000_000_900));
    $org = IdentityHarness::org(enforced: true);
    $uri = '/api/sync/pull';
    $proof = IdentityHarness::deviceProof($org['deviceKey'], 'GET', $uri, '[]', now()->getTimestampMs() + RequestProof::WINDOW_MS);
    $send = fn () => IdentityHarness::send($org, 'GET', $uri, headers: ['X-Clintra-Device-Proof' => $proof]);

    $send()->assertOk();
    foreach ([599_000, 599_200, 599_500, 599_900, 600_000] as $later) {
        Carbon::setTestNow(Carbon::createFromTimestampMs(1_797_000_000_900 + $later));
        expect(RequestProof::withinWindow(1_797_000_000_900 + RequestProof::WINDOW_MS))->toBeTrue();
        $send()->assertUnauthorized();
    }
});

test('a device proof is bound to its own device: the same request under another device token is refused', function () {
    $org = IdentityHarness::org(enforced: true);
    $other = IdentityHarness::org(enforced: true);
    $uri = '/api/sync/pull';
    $proof = IdentityHarness::deviceProof($org['deviceKey'], 'GET', $uri, '[]');

    IdentityHarness::send($other, 'GET', $uri, headers: ['X-Clintra-Device-Proof' => $proof])->assertUnauthorized();
    // A second device of the same clinic, with its own key: the first device's proof is not its own either.
    $secondDevice = $this->makeDevice($org['orgId'], $org['locationId'], $org['ownerId']);
    $secondKey = TestKey::make();
    $this->fx()->table('device')->where('id', $secondDevice)->update([
        'public_key' => json_encode($secondKey->jwk), 'public_key_bound_at' => now()->toIso8601String(),
    ]);
    $second = [...$org, 'deviceId' => $secondDevice, 'deviceKey' => $secondKey,
        'token' => (new Device(['id' => $secondDevice]))->createToken('second', ['membership:'.$org['ownerId']])->plainTextToken];
    IdentityHarness::send($second, 'GET', $uri, headers: ['X-Clintra-Device-Proof' => $proof])->assertUnauthorized();
    // Its nonce was never spent by those refusals: the owning device still gets through.
    IdentityHarness::send($org, 'GET', $uri, headers: ['X-Clintra-Device-Proof' => $proof])->assertOk();
});

dataset('enforced token routes', [
    ['GET', '/api/sync/pull'], ['GET', '/api/sync/bootstrap'], ['POST', '/api/sync/push'],
    ['GET', '/api/audit/pull'], ['POST', '/api/audit/push'], ['POST', '/api/staff'],
    ['PUT', '/api/staff/00000000-0000-4000-8000-000000000001/practitioner'],
    ['POST', '/api/support/codes'], ['POST', '/api/support/devices/00000000-0000-4000-8000-000000000001/end'],
    ['POST', '/api/auth/initial-pin'], ['POST', '/api/auth/login'], ['POST', '/api/auth/owner-recovery'], ['POST', '/api/auth/owner-setup'],
    ['POST', '/api/auth/password'], ['GET', '/api/auth/rollout'], ['POST', '/api/auth/rollout/enable'],
    ['GET', '/api/staff/credentials'], ['POST', '/api/staff/00000000-0000-4000-8000-000000000001'],
    ['POST', '/api/staff/00000000-0000-4000-8000-000000000001/password-reset'],
    ['DELETE', '/api/staff/credentials/00000000-0000-4000-8000-000000000001'],
    ['PUT', '/api/staff/00000000-0000-4000-8000-000000000001/username'],
    ['GET', '/api/isolation-probe'],
]);

test('an enforced organization refuses every token route without the device proof, with the generic 401', function (string $method, string $uri) {
    $org = IdentityHarness::org(enforced: true);

    foreach (['', 'v1.'.now()->getTimestampMs().'.'.IdentityHarness::nonce().'.'.str_repeat('A', 86)] as $proof) {
        IdentityHarness::send($org, $method, $uri, headers: ['X-Clintra-Device-Proof' => $proof])
            ->assertUnauthorized()->assertExactJson(['error' => 'unauthenticated', 'message' => 'يجب تسجيل الدخول']);
    }
})->with('enforced token routes');

test('a credential id another organization already holds is refused like any sign-in failure, and theirs is untouched', function () {
    $org = IdentityHarness::org();
    $other = IdentityHarness::org();
    IdentityHarness::member($org, 'assistant', [], 'mona', 'mona password 1');
    $theirs = IdentityHarness::credential($other, $other['ownerId']);
    $before = (array) $this->fx()->table('member_credentials')->where('id', $theirs['id'])->first();

    $body = ['username' => 'mona', 'password' => 'mona password 1', 'credential_id' => $theirs['id'],
        'credential_public_key' => TestKey::make()->jwk, 'device_public_key' => null];
    $response = IdentityHarness::send($org, 'POST', '/api/auth/login', $body);

    expect($response->status())->toBeIn([401, 409, 422]);
    expect($response->getContent())->not->toContain($other['orgId'])->not->toContain('member_credentials');
    expect((array) $this->fx()->table('member_credentials')->where('id', $theirs['id'])->first())->toEqual($before);
    expect($this->fx()->table('member_credentials')->where('org_id', $org['orgId'])->count())->toBe(0);
});

test('a clinic path never clears or moves identity_enforced_at', function () {
    $org = IdentityHarness::org(enforced: true);
    $owner = IdentityHarness::credential($org, $org['ownerId']);
    $enforcedAt = $this->fx()->table('organizations')->where('id', $org['orgId'])->value('identity_enforced_at');
    $op = [
        'op_id' => (string) Str::uuid(), 'entity' => 'organizations', 'entity_id' => $org['orgId'], 'action' => 'update',
        'base_rev' => 1, 'payload' => ['id' => $org['orgId'], 'identity_enforced_at' => null], 'created_at' => now()->toIso8601String(),
    ];

    $push = IdentityHarness::send($org, 'POST', '/api/sync/push', ['ops' => [IdentityHarness::signOp($org, $op, $owner)]]);
    expect($push->status() === 422 || $push->json('results.0.status') !== 'accepted')->toBeTrue();

    $member = [
        'op_id' => (string) Str::uuid(), 'entity' => 'memberships', 'entity_id' => $org['ownerId'], 'action' => 'update',
        'base_rev' => (int) $this->fx()->table('memberships')->where('id', $org['ownerId'])->value('rev'),
        'payload' => ['id' => $org['ownerId'], 'org_id' => $org['orgId'], 'identity_enforced_at' => null],
        'created_at' => now()->toIso8601String(),
    ];
    $push = IdentityHarness::send($org, 'POST', '/api/sync/push', ['ops' => [IdentityHarness::signOp($org, $member, $owner)]]);
    expect($push->status() === 422 || $push->json('results.0.status') !== 'accepted')->toBeTrue();

    // A second enable is a no-op that keeps the first timestamp.
    IdentityHarness::send($org, 'POST', '/api/auth/rollout/enable', ['password' => 'owner password 1'], $owner);
    expect($this->fx()->table('organizations')->where('id', $org['orgId'])->value('identity_enforced_at'))->toBe($enforcedAt);
});

test('owner recovery on a disabled clinic: a revoked device is refused generically and the code stays unused', function () {
    $org = IdentityHarness::org(enforced: false, bindDeviceKey: false);
    $code = ActivationCode::generate();
    $codeId = $this->makeActivationCode($org['orgId'], $org['locationId'], $code);
    $this->fx()->table('activation_codes')->where('id', $codeId)->update(['purpose' => 'owner_recovery']);
    $this->fx()->table('device')->where('id', $org['deviceId'])->update(['revoked_at' => now()->toIso8601String()]);
    $this->fx()->table('organizations')->where('id', $org['orgId'])->update(['disabled_at' => now()->toIso8601String(), 'disabled_reason' => 'audit']);
    $this->cleanupFirst(fn () => $this->fx()->table('organizations')->where('id', $org['orgId'])->update(['disabled_at' => null, 'disabled_reason' => null]));

    // The revoked device no longer resolves to an organization: the generic token refusal.
    IdentityHarness::send($org, 'POST', '/api/auth/owner-recovery', [
        'phone' => $org['ownerPhone'], 'code' => $code, 'username' => 'owner', 'password' => 'a new owner password',
    ])->assertUnauthorized()->assertExactJson(['error' => 'unauthenticated', 'message' => 'يجب تسجيل الدخول']);
    expect($this->fx()->table('activation_codes')->where('id', $codeId)->value('used_at'))->toBeNull();
});

test('owner recovery on a disabled clinic needs the bound device key\'s proof before it answers anything', function (bool $enforced) {
    $org = IdentityHarness::org(enforced: $enforced);
    $code = ActivationCode::generate();
    $codeId = $this->makeActivationCode($org['orgId'], $org['locationId'], $code);
    $this->fx()->table('activation_codes')->where('id', $codeId)->update(['purpose' => 'owner_recovery']);
    $this->fx()->table('organizations')->where('id', $org['orgId'])->update(['disabled_at' => now()->toIso8601String(), 'disabled_reason' => 'audit']);
    $this->cleanupFirst(fn () => $this->fx()->table('organizations')->where('id', $org['orgId'])->update(['disabled_at' => null, 'disabled_reason' => null]));
    $body = ['phone' => $org['ownerPhone'], 'code' => $code, 'username' => 'owner', 'password' => 'a new owner password'];
    $recover = fn (array $headers = []) => IdentityHarness::send($org, 'POST', '/api/auth/owner-recovery', $body, headers: $headers);

    $forged = IdentityHarness::deviceProof(TestKey::make(), 'POST', '/api/auth/owner-recovery', json_encode($body));
    foreach (['', $forged] as $proof) {
        $recover(['X-Clintra-Device-Proof' => $proof])
            ->assertUnauthorized()->assertExactJson(['error' => 'unauthenticated', 'message' => 'يجب تسجيل الدخول']);
    }
    // With the proof: the suspension, and still nothing written.
    $recover()->assertForbidden()->assertJsonPath('error', 'org_disabled');
    expect($this->fx()->table('activation_codes')->where('id', $codeId)->value('used_at'))->toBeNull();
})->with(['enforced' => true, 'not enforced' => false]);

test('device_bound_key answers only for a live device of the calling membership\'s organization', function () {
    $org = IdentityHarness::org();
    $other = IdentityHarness::org();
    $key = fn (string $memberId, string $deviceId) => $this->withMembership($this->asApp(), $memberId,
        fn ($db) => $db->selectOne('SELECT device_bound_key(?)::text AS key', [$deviceId])->key);

    expect(json_decode($key($org['ownerId'], $org['deviceId']), true))->toEqual($org['deviceKey']->jwk);
    $this->fx()->table('organizations')->where('id', $org['orgId'])->update(['disabled_at' => now()->toIso8601String(), 'disabled_reason' => 'audit']);
    $this->cleanupFirst(fn () => $this->fx()->table('organizations')->where('id', $org['orgId'])->update(['disabled_at' => null, 'disabled_reason' => null]));
    expect($key($org['ownerId'], $org['deviceId']))->not->toBeNull()
        ->and($key($org['ownerId'], $other['deviceId']))->toBeNull()
        ->and($key($other['ownerId'], $org['deviceId']))->toBeNull();
    $this->fx()->table('device')->where('id', $org['deviceId'])->update(['revoked_at' => now()->toIso8601String()]);
    expect($key($org['ownerId'], $org['deviceId']))->toBeNull();
});

test('two connections setting the first owner PIN: the second waits for the first and then gets pin_already_set', function () {
    $org = IdentityHarness::org();
    $this->fx()->table('memberships')->where('id', $org['ownerId'])->update(['pin_hash' => null, 'pin_salt' => null]);
    $this->makeActivationCode($org['orgId'], $org['locationId'], ActivationCode::generate(), [
        'used_at' => now(), 'used_by_device_id' => $org['deviceId'],
    ]);
    $cfg = config('database.connections.pgsql');
    $connect = fn () => new PDO("pgsql:host={$cfg['host']};port={$cfg['port']};dbname={$cfg['database']}",
        $cfg['username'], $cfg['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    [$first, $second] = [$connect(), $connect()];
    $set = function (PDO $pdo, string $hash) use ($org) {
        $pdo->prepare('SELECT set_initial_owner_pin(?::jsonb)')->execute([json_encode([
            'pin_hash' => $hash, 'pin_salt' => str_repeat('b', 32), 'audit_id' => (string) Str::uuid(),
            'device_id' => $org['deviceId'],
        ])]);
    };
    foreach ([$first, $second] as $pdo) {
        $pdo->beginTransaction();
        $pdo->prepare("SELECT set_config('app.membership_id', ?, true)")->execute([$org['ownerId']]);
    }

    $set($first, str_repeat('a', 64));
    $second->exec("SET LOCAL lock_timeout = '1500ms'");
    $whileOpen = null;
    try {
        $set($second, str_repeat('c', 64));
    } catch (PDOException $e) {
        $whileOpen = $e->getCode();
    }
    $second->rollBack();
    $first->commit();

    $second->beginTransaction();
    $second->prepare("SELECT set_config('app.membership_id', ?, true)")->execute([$org['ownerId']]);
    $afterCommit = null;
    try {
        $set($second, str_repeat('c', 64));
        $second->commit();
    } catch (PDOException $e) {
        $afterCommit = $e->getCode();
        $second->rollBack();
    }

    expect($whileOpen)->toBe('55P03')
        ->and($afterCommit)->toBe('CL409')
        ->and($this->fx()->table('memberships')->where('id', $org['ownerId'])->value('pin_hash'))->toBe(str_repeat('a', 64))
        ->and($this->fx()->table('audit_log')->where('org_id', $org['orgId'])->where('entity', 'memberships')->count())->toBe(1);
});

// An enforced clinic's owner chooses a PIN only through owner setup, so the legacy
// first-owner endpoint refuses even the first device with its proof.
test('in an enforced organization the initial owner PIN endpoint needs the device proof and then refuses everyone', function () {
    $org = IdentityHarness::org(enforced: true);
    $this->fx()->table('memberships')->where('id', $org['ownerId'])->update(['pin_hash' => null, 'pin_salt' => null]);
    $this->makeActivationCode($org['orgId'], $org['locationId'], ActivationCode::generate(), [
        'used_at' => now(), 'used_by_device_id' => $org['deviceId'],
    ]);
    $body = ['pin_hash' => str_repeat('a', 64), 'pin_salt' => str_repeat('b', 32)];

    IdentityHarness::send($org, 'POST', '/api/auth/initial-pin', $body, headers: ['X-Clintra-Device-Proof' => ''])->assertUnauthorized();

    $staffId = IdentityHarness::member($org, 'manager', ['staff.manage']);
    $staffToken = (new Device(['id' => $org['deviceId']]))->createToken('staff', ['membership:'.$staffId])->plainTextToken;
    IdentityHarness::send([...$org, 'token' => $staffToken], 'POST', '/api/auth/initial-pin', $body)->assertNotFound();
    expect($this->fx()->table('memberships')->where('id', $org['ownerId'])->value('pin_hash'))->toBeNull();

    IdentityHarness::send($org, 'POST', '/api/auth/initial-pin', $body)->assertNotFound();
    expect($this->fx()->table('memberships')->where('id', $org['ownerId'])->value('pin_hash'))->toBeNull();
});

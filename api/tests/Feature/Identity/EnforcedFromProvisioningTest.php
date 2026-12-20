<?php

use App\Models\Device;
use App\Support\ActivationCode;
use App\Support\Identity\Password;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\IdentityHarness;
use Tests\Support\TestKey;

/**
 * Clinics enforced from provisioning (local study 01, approved): the device
 * key is bound at registration, an enforced clinic refuses a device without
 * one, provision_organization can create the clinic enforced, and the owner
 * creates their account from the clinic's first device
 * (POST /api/auth/owner-setup, auth_set_first_owner_account).
 */
const OWNER_PERMISSIONS = ['reports.view', 'services.manage', 'invoices.edit_items', 'invoices.void', 'cash.close',
    'staff.manage', 'schedules.manage', 'clinical.view', 'patients.archive', 'messages.send'];

beforeEach(function () {
    RateLimiter::clear('device-register:ip:127.0.0.1');
});

/**
 * A clinic as provisioning leaves it: one location, an active owner with no
 * username, password or PIN, and $codes unused device codes, created one
 * second apart in order. $enforced sets identity_enforced_at and the owner's
 * permissions.
 *
 * @return array{orgId: string, locationId: string, ownerId: string, phone: string, codes: list<string>}
 */
function provisionedClinic(bool $enforced = true, int $codes = 1): array
{
    $test = test();
    $orgId = $test->makeOrganization('enforced-'.Str::random(6));
    $test->cleanupFirst(function () use ($orgId) {
        IdentityHarness::cleanup($orgId);
        test()->fx()->table('device')->where('org_id', $orgId)->delete();
    });
    $locationId = $test->makeLocation($orgId);
    $phone = '+2010'.random_int(10000000, 99999999);
    $userId = $test->makeUser('owner');
    $test->fx()->table('users')->where('id', $userId)->update(['phone' => $phone]);
    $ownerId = $test->makeMembership($userId, $orgId, [
        'role' => 'owner', 'username' => null, 'pin_hash' => null, 'pin_salt' => null,
        'permissions' => $enforced ? '{'.implode(',', OWNER_PERMISSIONS).'}' : '{}',
    ]);
    if ($enforced) {
        $test->fx()->table('organizations')->where('id', $orgId)->update(['identity_enforced_at' => now()->toIso8601String()]);
    }
    $plain = [];
    for ($i = 0; $i < $codes; $i++) {
        $plain[] = $code = ActivationCode::generate();
        $test->makeActivationCode($orgId, $locationId, $code, ['created_at' => now()->subMinutes(10)->addSeconds($i)]);
    }

    return ['orgId' => $orgId, 'locationId' => $locationId, 'ownerId' => $ownerId, 'phone' => $phone, 'codes' => $plain];
}

/**
 * POST /api/devices/register as the app sends it: with $key, the device key
 * and a device proof it signed over exactly this body.
 *
 * @return array{response: TestResponse, deviceId: string, key: ?TestKey}
 */
function registerDevice(array $clinic, int $code = 0, ?TestKey $key = null, ?TestKey $signer = null): array
{
    $deviceId = (string) Str::uuid();
    $data = ['phone' => $clinic['phone'], 'activation_code' => $clinic['codes'][$code], 'device_id' => $deviceId];
    $headers = [];
    if ($key !== null) {
        $data['device_public_key'] = $key->jwk;
        $headers['X-Clintra-Device-Proof'] = IdentityHarness::deviceProof($signer ?? $key, 'POST', '/api/devices/register', json_encode($data));
    }
    test()->flushHeaders();

    return ['response' => test()->withHeaders($headers)->postJson('/api/devices/register', $data), 'deviceId' => $deviceId, 'key' => $key];
}

/** The registered device as IdentityHarness::send() expects an organization. */
function asDevice(array $clinic, array $registration): array
{
    return [
        'orgId' => $clinic['orgId'], 'locationId' => $clinic['locationId'], 'ownerId' => $clinic['ownerId'],
        'deviceId' => $registration['deviceId'], 'token' => $registration['response']->json('token'),
        'deviceKey' => $registration['key'],
    ];
}

/** @return array<string, mixed> */
function ownerSetupBody(?TestKey $credentialKey = null, array $overrides = []): array
{
    return array_merge([
        'username' => 'Dr.Sami',
        'password' => 'a long owner password',
        'pin_hash' => str_repeat('ab', 32),
        'pin_salt' => str_repeat('cd', 16),
        'credential_id' => (string) Str::uuid(),
        'credential_public_key' => ($credentialKey ?? TestKey::make())->jwk,
    ], $overrides);
}

test('a device key sent at registration is bound in the same transaction, on any clinic', function () {
    $clinic = provisionedClinic(enforced: false);
    $key = TestKey::make();

    $registration = registerDevice($clinic, key: $key);

    $registration['response']->assertOk()->assertJsonMissing(['owner_setup' => 'this_device']);
    expect($registration['response']->json())->not->toHaveKey('owner_setup');
    $device = $this->fx()->table('device')->where('id', $registration['deviceId'])->first();
    expect(collect(json_decode($device->public_key, true))->sortKeys()->all())->toBe(collect($key->jwk)->sortKeys()->all());
    expect($device->public_key_bound_at)->not->toBeNull();
    $audit = json_decode($this->fx()->table('audit_log')->where('entity', 'device')->where('entity_id', $registration['deviceId'])->value('after'), true);
    expect($audit)->toHaveKey('public_key_bound_at');
});

test('without a key a clinic that is not enforced registers as before', function () {
    $clinic = provisionedClinic(enforced: false);

    $registration = registerDevice($clinic);

    $registration['response']->assertOk();
    expect($this->fx()->table('device')->where('id', $registration['deviceId'])->value('public_key'))->toBeNull();
});

test('an enforced clinic tells an app that sends no key to update, and writes nothing', function () {
    $clinic = provisionedClinic();

    $registration = registerDevice($clinic);

    $registration['response']->assertStatus(426)->assertExactJson([
        'error' => 'app_update_required',
        'message' => 'نسخة التطبيق على هذا الجهاز قديمة. حدّث الصفحة ثم حاول مرة أخرى.',
    ]);
    expect($this->fx()->table('device')->where('org_id', $clinic['orgId'])->count())->toBe(0);
    expect($this->fx()->table('activation_codes')->where('code_hash', ActivationCode::hash($clinic['codes'][0]))->value('used_at'))->toBeNull();
    // The right request afterwards still works.
    registerDevice($clinic, key: TestKey::make())['response']->assertOk();
});

test('the update answer uses up no registration attempt', function () {
    $clinic = provisionedClinic();

    registerDevice($clinic)['response']->assertStatus(426);

    expect(RateLimiter::attempts('device-register:ip:127.0.0.1'))->toBe(0);
});

test('a clinic enforced later, whose owner has an account, still takes an older app\'s keyless device', function () {
    $clinic = provisionedClinic();
    $this->fx()->table('memberships')->where('id', $clinic['ownerId'])->update(['username' => 'owner']);

    $registration = registerDevice($clinic);

    $registration['response']->assertOk();
    expect($registration['response']->json())->not->toHaveKey('owner_setup');
    expect($this->fx()->table('device')->where('id', $registration['deviceId'])->value('public_key'))->toBeNull();
});

test('an app that sends no key and a wrong code gets the generic failure, not the update answer', function () {
    $clinic = provisionedClinic();
    $clinic['codes'][0] = ActivationCode::generate();

    registerDevice($clinic)['response']->assertStatus(401)->assertJson(['error' => 'registration_failed']);
});

test('a key whose proof another key signed is refused generically, and nothing is written', function () {
    $clinic = provisionedClinic();

    registerDevice($clinic, key: TestKey::make(), signer: TestKey::make())['response']
        ->assertStatus(401)->assertJson(['error' => 'registration_failed']);

    expect($this->fx()->table('device')->where('org_id', $clinic['orgId'])->count())->toBe(0);
    expect($this->fx()->table('activation_codes')->where('code_hash', ActivationCode::hash($clinic['codes'][0]))->value('used_at'))->toBeNull();
});

test('a key with no proof at all is refused', function () {
    $clinic = provisionedClinic();
    test()->flushHeaders();

    $this->postJson('/api/devices/register', [
        'phone' => $clinic['phone'], 'activation_code' => $clinic['codes'][0], 'device_id' => (string) Str::uuid(),
        'device_public_key' => TestKey::make()->jwk,
    ])->assertStatus(401);

    expect($this->fx()->table('device')->where('org_id', $clinic['orgId'])->count())->toBe(0);
});

test('a malformed key is a validation error', function () {
    $clinic = provisionedClinic();

    $this->postJson('/api/devices/register', [
        'phone' => $clinic['phone'], 'activation_code' => $clinic['codes'][0], 'device_id' => (string) Str::uuid(),
        'device_public_key' => ['kty' => 'EC', 'crv' => 'P-384', 'x' => 'a', 'y' => 'b'],
    ])->assertStatus(422)->assertJsonValidationErrors('device_public_key');
});

test('register_device itself refuses a malformed key and an unknown key name', function () {
    $clinic = provisionedClinic();
    $call = fn (array $extra) => $this->asApp()->select('select register_device(?::jsonb)', [json_encode([
        'device_id' => (string) Str::uuid(), 'phone' => $clinic['phone'], 'code_hash' => ActivationCode::hash($clinic['codes'][0]),
        'audit_device_id' => (string) Str::uuid(), 'audit_code_used_id' => (string) Str::uuid(), ...$extra,
    ])]);

    expect(fn () => $call(['device_public_key' => ['kty' => 'EC', 'crv' => 'P-256', 'x' => 'short', 'y' => 'short']]))
        ->toThrow(QueryException::class, 'device_public_key must be a P-256 JWK');
    expect(fn () => $call(['device_public_key' => 'not an object']))->toThrow(QueryException::class, 'device_public_key must be a P-256 JWK');
    expect(fn () => $call(['device_key' => TestKey::make()->jwk]))->toThrow(QueryException::class, 'unknown payload key');
    expect(fn () => $call([]))->toThrow(QueryException::class, 'device key required');
});

test('on an enforced clinic whose owner has no account, the first device creates it and later ones wait', function () {
    $clinic = provisionedClinic(codes: 2);

    $first = registerDevice($clinic, 0, TestKey::make());
    $first['response']->assertOk()->assertJson(['owner_setup' => 'this_device']);
    expect($first['response']->json('identity_enforced_at'))->not->toBeNull();
    $owner = collect($first['response']->json('memberships'))->firstWhere('id', $clinic['ownerId']);
    expect($owner['username'])->toBeNull();
    expect($owner['permissions'])->toBe(OWNER_PERMISSIONS);

    registerDevice($clinic, 1, TestKey::make())['response']->assertOk()->assertJson(['owner_setup' => 'first_device']);
});

test('the first device is the one that used the earliest code, whatever order the codes are used in', function () {
    $clinic = provisionedClinic(codes: 2);

    $later = registerDevice($clinic, 1, TestKey::make());
    $later['response']->assertOk()->assertJson(['owner_setup' => 'this_device']);
    $earlier = registerDevice($clinic, 0, TestKey::make());
    $earlier['response']->assertOk()->assertJson(['owner_setup' => 'this_device']);

    // The earliest code's device is the first device now; the other one is refused.
    IdentityHarness::send(asDevice($clinic, $later), 'POST', '/api/auth/owner-setup', ownerSetupBody())->assertStatus(403);
    IdentityHarness::send(asDevice($clinic, $earlier), 'POST', '/api/auth/owner-setup', ownerSetupBody())->assertOk();
});

test('once the owner has an account, a new device is not told to wait', function () {
    $clinic = provisionedClinic(codes: 2);
    $this->fx()->table('memberships')->where('id', $clinic['ownerId'])->update(['username' => 'owner']);

    $response = registerDevice($clinic, 0, TestKey::make())['response'];

    $response->assertOk();
    expect($response->json())->not->toHaveKey('owner_setup');
});

test('owner setup creates username, password, PIN and this device\'s credential in one step', function () {
    $clinic = provisionedClinic();
    $device = asDevice($clinic, registerDevice($clinic, key: TestKey::make()));
    $credentialKey = TestKey::make();
    $body = ownerSetupBody($credentialKey);
    $rev = (int) $this->fx()->table('memberships')->where('id', $clinic['ownerId'])->value('rev');

    $response = IdentityHarness::send($device, 'POST', '/api/auth/owner-setup', $body);

    $response->assertOk()->assertExactJson([
        'membership_id' => $clinic['ownerId'], 'role' => 'owner', 'permissions' => OWNER_PERMISSIONS,
        'display_name' => null, 'username' => 'dr.sami', 'pin_hash' => $body['pin_hash'], 'pin_salt' => $body['pin_salt'],
        'rev' => $rev + 1, 'must_change_password' => false, 'credential_id' => $body['credential_id'],
    ]);
    $member = $this->fx()->table('memberships')->where('id', $clinic['ownerId'])->first();
    expect([$member->username, $member->pin_hash, $member->pin_salt])->toBe(['dr.sami', $body['pin_hash'], $body['pin_salt']]);
    $password = $this->fx()->table('member_passwords')->where('membership_id', $clinic['ownerId'])->first();
    expect(Password::verify('a long owner password', $password->password_hash))->toBeTrue();
    expect($password->must_change)->toBeFalse();
    $credential = $this->fx()->table('member_credentials')->where('id', $body['credential_id'])->first();
    expect([$credential->membership_id, $credential->device_id, $credential->revoked_at])->toBe([$clinic['ownerId'], $device['deviceId'], null]);
    expect(collect(json_decode($credential->public_key, true))->sortKeys()->all())->toBe(collect($credentialKey->jwk)->sortKeys()->all());
    expect($this->fx()->table('audit_log')->where('org_id', $clinic['orgId'])
        ->whereIn('entity', ['memberships', 'member_passwords', 'member_credentials'])->pluck('entity')->sort()->values()->all())
        ->toBe(['member_credentials', 'member_passwords', 'memberships']);
    $ledger = $this->fx()->table('sync_ledger')->where('entity_id', $clinic['ownerId'])->first();
    expect([(int) $ledger->rev, $ledger->device_id])->toBe([$rev + 1, $device['deviceId']]);
    $audit = $this->fx()->table('audit_log')->where('org_id', $clinic['orgId'])->pluck('after')->implode(' ');
    expect($audit)->not->toContain('a long owner password')->not->toContain($body['pin_hash']);

    // The new credential signs the owner's requests.
    IdentityHarness::send($device, 'GET', '/api/staff/credentials', credential: ['id' => $body['credential_id'], 'key' => $credentialKey])->assertOk();
});

test('owner setup works once; afterwards the owner signs in instead', function () {
    $clinic = provisionedClinic();
    $device = asDevice($clinic, registerDevice($clinic, key: TestKey::make()));
    IdentityHarness::send($device, 'POST', '/api/auth/owner-setup', ownerSetupBody())->assertOk();

    IdentityHarness::send($device, 'POST', '/api/auth/owner-setup', ownerSetupBody(overrides: ['username' => 'other']))
        ->assertStatus(409)->assertJson(['error' => 'owner_account_exists']);
    expect($this->fx()->table('memberships')->where('id', $clinic['ownerId'])->value('username'))->toBe('dr.sami');
});

test('owner setup is refused from any device but the first, and writes nothing', function () {
    $clinic = provisionedClinic(codes: 2);
    registerDevice($clinic, 0, TestKey::make());
    $second = asDevice($clinic, registerDevice($clinic, 1, TestKey::make()));

    IdentityHarness::send($second, 'POST', '/api/auth/owner-setup', ownerSetupBody())
        ->assertStatus(403)->assertExactJson([
            'error' => 'owner_setup_unavailable', 'message' => 'إنشاء الحساب متاح من أول جهاز اتسجّل للعيادة بس.',
        ]);
    expect($this->fx()->table('member_passwords')->where('membership_id', $clinic['ownerId'])->exists())->toBeFalse();
    expect($this->fx()->table('memberships')->where('id', $clinic['ownerId'])->value('username'))->toBeNull();
});

test('owner setup is refused on a clinic that is not enforced', function () {
    $clinic = provisionedClinic(enforced: false);
    $device = asDevice($clinic, registerDevice($clinic, key: TestKey::make()));

    IdentityHarness::send($device, 'POST', '/api/auth/owner-setup', ownerSetupBody())->assertStatus(403);
    expect($this->fx()->table('member_passwords')->where('membership_id', $clinic['ownerId'])->exists())->toBeFalse();
});

test('owner setup needs the device key\'s proof', function () {
    $clinic = provisionedClinic();
    $device = asDevice($clinic, registerDevice($clinic, key: TestKey::make()));

    IdentityHarness::send($device, 'POST', '/api/auth/owner-setup', ownerSetupBody(),
        headers: ['X-Clintra-Device-Proof' => IdentityHarness::deviceProof(TestKey::make(), 'POST', '/api/auth/owner-setup', '{}')])
        ->assertStatus(401);
    expect($this->fx()->table('member_passwords')->where('membership_id', $clinic['ownerId'])->exists())->toBeFalse();
});

test('owner setup refuses a username another member holds, a weak password and a malformed PIN, writing nothing', function () {
    $clinic = provisionedClinic();
    $device = asDevice($clinic, registerDevice($clinic, key: TestKey::make()));
    IdentityHarness::member($device, username: 'taken');

    IdentityHarness::send($device, 'POST', '/api/auth/owner-setup', ownerSetupBody(overrides: ['username' => 'TAKEN']))
        ->assertStatus(409)->assertJson(['error' => 'username_taken']);
    IdentityHarness::send($device, 'POST', '/api/auth/owner-setup', ownerSetupBody(overrides: ['password' => 'short']))
        ->assertStatus(422)->assertJson(['error' => 'password_rejected']);
    IdentityHarness::send($device, 'POST', '/api/auth/owner-setup', ownerSetupBody(overrides: ['username' => 'a b']))
        ->assertStatus(422)->assertJson(['error' => 'username_invalid']);
    IdentityHarness::send($device, 'POST', '/api/auth/owner-setup', ownerSetupBody(overrides: ['pin_hash' => 'ABC']))
        ->assertStatus(422);

    expect($this->fx()->table('member_passwords')->where('membership_id', $clinic['ownerId'])->exists())->toBeFalse();
    expect($this->fx()->table('member_credentials')->where('membership_id', $clinic['ownerId'])->exists())->toBeFalse();
    expect($this->fx()->table('memberships')->where('id', $clinic['ownerId'])->value('pin_hash'))->toBeNull();
});

test('owner setup is refused to a member who is not the owner', function () {
    $clinic = provisionedClinic();
    $device = asDevice($clinic, registerDevice($clinic, key: TestKey::make()));
    $assistant = IdentityHarness::member($device);
    $device['token'] = (new Device(['id' => $device['deviceId']]))->createToken('x', ['membership:'.$assistant])->plainTextToken;

    IdentityHarness::send($device, 'POST', '/api/auth/owner-setup', ownerSetupBody())->assertStatus(403);
    expect($this->fx()->table('member_passwords')->where('org_id', $clinic['orgId'])->exists())->toBeFalse();
});

test('owner setup is refused once the first device is revoked, and on a suspended clinic', function () {
    $clinic = provisionedClinic();
    $device = asDevice($clinic, registerDevice($clinic, key: TestKey::make()));
    $payload = fn () => [
        'device_id' => $device['deviceId'], 'username' => 'owner', 'password_hash' => Password::hash('a long owner password'),
        'pin_hash' => str_repeat('ab', 32), 'pin_salt' => str_repeat('cd', 16), 'credential_id' => (string) Str::uuid(),
        'credential_public_key' => TestKey::make()->jwk, 'audit_membership_id' => (string) Str::uuid(),
        'audit_password_id' => (string) Str::uuid(), 'audit_credential_id' => (string) Str::uuid(),
    ];
    $call = fn () => $this->withMembership($this->asApp(), $clinic['ownerId'],
        fn ($db) => $db->select('select auth_set_first_owner_account(?::jsonb)', [json_encode($payload())]));

    $this->fx()->table('organizations')->where('id', $clinic['orgId'])->update(['disabled_at' => now()->toIso8601String(), 'disabled_reason' => 'test']);
    expect($call)->toThrow(QueryException::class);
    $this->fx()->table('organizations')->where('id', $clinic['orgId'])->update(['disabled_at' => null, 'disabled_reason' => null]);

    $this->fx()->table('device')->where('id', $device['deviceId'])->update(['revoked_at' => now()->toIso8601String()]);
    expect($call)->toThrow(QueryException::class, 'unavailable');
    expect($this->fx()->table('member_passwords')->where('org_id', $clinic['orgId'])->exists())->toBeFalse();
});

test('auth_set_first_owner_account refuses a payload that is not exactly its shape', function () {
    $clinic = provisionedClinic();
    $device = asDevice($clinic, registerDevice($clinic, key: TestKey::make()));
    $valid = [
        'device_id' => $device['deviceId'], 'username' => 'owner', 'password_hash' => Password::hash('a long owner password'),
        'pin_hash' => str_repeat('ab', 32), 'pin_salt' => str_repeat('cd', 16), 'credential_id' => (string) Str::uuid(),
        'credential_public_key' => TestKey::make()->jwk, 'audit_membership_id' => (string) Str::uuid(),
        'audit_password_id' => (string) Str::uuid(), 'audit_credential_id' => (string) Str::uuid(),
    ];
    $call = fn (array $p) => $this->withMembership($this->asApp(), $clinic['ownerId'],
        fn ($db) => $db->select('select auth_set_first_owner_account(?::jsonb)', [json_encode($p)]));

    foreach ([
        array_merge($valid, ['extra' => 1]),
        array_diff_key($valid, ['audit_credential_id' => 1]),
        array_merge($valid, ['password_hash' => 'plain text']),
        array_merge($valid, ['pin_salt' => str_repeat('cd', 15)]),
        array_merge($valid, ['credential_public_key' => ['kty' => 'EC', 'crv' => 'P-256', 'x' => 'x', 'y' => 'y']]),
        array_merge($valid, ['device_id' => 'not-a-uuid']),
    ] as $payload) {
        expect(fn () => $call($payload))->toThrow(QueryException::class, 'invalid payload');
    }
    expect($this->fx()->table('member_passwords')->where('org_id', $clinic['orgId'])->exists())->toBeFalse();
});

test('provision_organization creates an enforced clinic with the owner\'s permissions and no PIN', function () {
    $payload = provisioningPayload(['identity_enforced' => true, 'pin_hash' => null, 'pin_salt' => null]);
    test()->cleanupFirst(fn () => removeProvisioned($payload));

    $this->asOwner()->select('select provision_organization(?::jsonb)', [json_encode($payload)]);

    expect($this->fx()->table('organizations')->where('id', $payload['org_id'])->value('identity_enforced_at'))->not->toBeNull();
    $owner = $this->fx()->table('memberships')->where('id', $payload['membership_id'])->first();
    expect($owner->permissions)->toBe('{'.implode(',', OWNER_PERMISSIONS).'}');
    expect([$owner->pin_hash, $owner->username])->toBe([null, null]);
    $audit = json_decode($this->fx()->table('audit_log')->where('id', $payload['audit_organization_id'])->value('after'), true);
    expect($audit)->toHaveKey('identity_enforced_at');
});

test('provision_organization without the switch, or with it off, creates a clinic as before', function (?bool $switch) {
    $payload = provisioningPayload($switch === null ? [] : ['identity_enforced' => $switch]);
    test()->cleanupFirst(fn () => removeProvisioned($payload));

    $this->asOwner()->select('select provision_organization(?::jsonb)', [json_encode($payload)]);

    expect($this->fx()->table('organizations')->where('id', $payload['org_id'])->value('identity_enforced_at'))->toBeNull();
    expect($this->fx()->table('memberships')->where('id', $payload['membership_id'])->value('permissions'))->toBe('{}');
})->with([null, false]);

test('provision_organization refuses a PIN for an enforced clinic and a switch that is not boolean', function () {
    foreach ([
        [provisioningPayload(['identity_enforced' => true]), 'provisioned without a PIN'],
        [provisioningPayload(['identity_enforced' => 'yes']), 'identity_enforced must be boolean'],
    ] as [$payload, $message]) {
        expect(fn () => $this->asOwner()->select('select provision_organization(?::jsonb)', [json_encode($payload)]))
            ->toThrow(QueryException::class, $message);
        expect($this->fx()->table('organizations')->where('id', $payload['org_id'])->exists())->toBeFalse();
    }
});

/** @return array<string, mixed> */
function provisioningPayload(array $overrides = []): array
{
    $orgId = (string) Str::uuid();
    $template = test()->makeSpecialtyTemplate(null, 'enforced-'.Str::random(8));

    return array_merge([
        'org_id' => $orgId, 'org_name' => 'Enforced '.Str::random(6), 'plan_tier' => 'small',
        'location_id' => (string) Str::uuid(), 'location_name' => 'Main', 'location_address' => 'Cairo',
        'location_phone' => '+20223456789', 'location_org_id' => $orgId,
        'user_id' => (string) Str::uuid(), 'user_full_name' => 'Owner', 'user_phone' => '+2010'.random_int(10000000, 99999999),
        'practitioner_id' => (string) Str::uuid(), 'practitioner_title' => 'Dr', 'practitioner_org_id' => $orgId,
        'specialty_id' => $template, 'practitioner_location_id' => (string) Str::uuid(),
        'membership_id' => (string) Str::uuid(), 'membership_org_id' => $orgId, 'role' => 'owner',
        'location_scope' => 'all', 'practitioner_scope' => 'all',
        'pin_hash' => str_repeat('ab', 32), 'pin_salt' => str_repeat('cd', 16),
        'activation_code_id' => (string) Str::uuid(), 'activation_code_hash' => hash('sha256', Str::random(20)),
        'activation_code_expires_at' => now()->addDay()->toIso8601String(),
        'audit_organization_id' => (string) Str::uuid(), 'audit_location_id' => (string) Str::uuid(),
        'audit_user_id' => (string) Str::uuid(), 'audit_practitioner_id' => (string) Str::uuid(),
        'audit_practitioner_location_id' => (string) Str::uuid(), 'audit_membership_id' => (string) Str::uuid(),
        'audit_activation_code_id' => (string) Str::uuid(),
    ], $overrides);
}

function removeProvisioned(array $payload): void
{
    $fx = test()->fx();
    $orgId = $payload['org_id'];
    $fx->table('audit_log')->where('org_id', $orgId)->delete();
    $fx->table('activation_codes')->where('org_id', $orgId)->delete();
    $fx->table('memberships')->where('org_id', $orgId)->delete();
    $fx->table('practitioner_locations')->where('id', $payload['practitioner_location_id'])->delete();
    $fx->table('practitioners')->where('org_id', $orgId)->delete();
    $fx->table('users')->where('org_id', $orgId)->delete();
    $fx->table('locations')->where('org_id', $orgId)->delete();
    $fx->table('organizations')->where('id', $orgId)->delete();
}

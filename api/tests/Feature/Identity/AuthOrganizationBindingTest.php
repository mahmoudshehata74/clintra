<?php

use App\Support\ActivationCode;
use App\Support\Identity\Password;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Tests\Support\IdentityHarness;
use Tests\Support\TestKey;

/**
 * The auth functions take the device id from the server; each accepts only a
 * device of the calling membership's own organization
 * (2026_09_12_000074_bind_auth_functions_to_organization.php).
 */

/** Calls an auth function as clintra_app under $memberId; the result, or the refusal's message. */
function callAuthAs(string $memberId, string $function, array $payload): array|string
{
    try {
        return test()->withMembership(test()->asApp(), $memberId, fn ($db) => json_decode(
            $db->selectOne("SELECT {$function}(?::jsonb) AS r", [json_encode($payload)])->r, true));
    } catch (QueryException $e) {
        return $e->getMessage();
    }
}

test('auth_login_begin refuses a device of another organization and records no attempt', function () {
    $a = IdentityHarness::org();
    $b = IdentityHarness::org();
    IdentityHarness::member($b, 'assistant', [], 'victim', 'victim password 1');
    $payload = ['device_id' => $b['deviceId'], 'username' => 'victim', 'kind' => 'login'];

    expect(callAuthAs($a['ownerId'], 'auth_login_begin', $payload))->toBeString()->toContain('auth: not allowed');
    expect($this->fx()->table('login_attempts')->where('org_id', $b['orgId'])->count())->toBe(0);
    expect(callAuthAs($b['ownerId'], 'auth_login_begin', $payload))->toBeArray()->toHaveKey('password_hash');
});

test('auth_login_complete refuses an attempt of another organization and mints no credential', function () {
    $a = IdentityHarness::org();
    $b = IdentityHarness::org();
    $victim = IdentityHarness::member($b, 'assistant', [], 'victim', 'victim password 1');
    $begin = callAuthAs($b['ownerId'], 'auth_login_begin', ['device_id' => $b['deviceId'], 'username' => 'victim', 'kind' => 'login']);
    $payload = [
        'device_id' => $b['deviceId'], 'attempt_id' => $begin['attempt_id'], 'membership_id' => $victim,
        'credential_id' => (string) Str::uuid(), 'credential_public_key' => TestKey::make()->jwk,
        'device_public_key' => null, 'rehash' => null, 'audit_id' => (string) Str::uuid(),
    ];

    expect(callAuthAs($a['ownerId'], 'auth_login_complete', $payload))->toBeString()->toContain('auth: not allowed');
    expect($this->fx()->table('member_credentials')->where('org_id', $b['orgId'])->count())->toBe(0);
    expect(callAuthAs($b['ownerId'], 'auth_login_complete', $payload))->toBeArray()->toHaveKey('membership_id', $victim);
});

test('auth_recover_owner refuses a caller of another organization and leaves the code unused', function () {
    $a = IdentityHarness::org();
    $b = IdentityHarness::org();
    $code = ActivationCode::generate();
    $codeId = $this->makeActivationCode($b['orgId'], $b['locationId'], $code);
    $this->fx()->table('activation_codes')->where('id', $codeId)->update(['purpose' => 'owner_recovery']);
    $payload = [
        'code_hash' => ActivationCode::hash($code), 'phone' => $b['ownerPhone'], 'username' => 'owner',
        'new_hash' => Password::hash('a new owner password'), 'device_id' => $b['deviceId'], 'audit_id' => (string) Str::uuid(),
    ];

    expect(callAuthAs($a['ownerId'], 'auth_recover_owner', $payload))->toBeString()->toContain('recovery failed');
    expect($this->fx()->table('activation_codes')->where('id', $codeId)->value('used_at'))->toBeNull();
    expect(callAuthAs($b['ownerId'], 'auth_recover_owner', $payload))->toBeArray()->toHaveKey('membership_id', $b['ownerId']);
});

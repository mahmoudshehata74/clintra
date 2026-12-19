<?php

use App\Support\ActivationCode;
use App\Support\Identity\Es256;
use Illuminate\Cache\RateLimiter as CacheRateLimiter;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\IdentityHarness;
use Tests\Support\TestKey;

/**
 * The two unauthenticated code endpoints, POST /api/devices/register and
 * POST /api/support/exchange (and owner recovery's code key): per-address
 * limits keyed by the IPv4 address or the IPv6 /64, a global cap per minute
 * across every caller, and cache keys that never hold a submitted code or its
 * plain SHA-256 (the stored code_hash).
 */
beforeEach(function () {
    config(['deployment.trusted_proxies' => ['127.0.0.1']]);
});

function registerFrom(string $ip, ?string $phone = null, ?string $code = null): TestResponse
{
    return test()->withHeaders(['X-Forwarded-For' => $ip])->postJson('/api/devices/register', [
        'phone' => $phone ?? '+201099999999',
        'activation_code' => $code ?? ActivationCode::generate(),
        'device_id' => (string) Str::uuid(),
    ]);
}

function exchangeFrom(string $ip, ?string $code = null): TestResponse
{
    return test()->withHeaders(['X-Forwarded-For' => $ip])->postJson('/api/support/exchange', [
        'exchange_code' => $code ?? ActivationCode::generate(),
        'device_public_key' => TestKey::make()->jwk,
    ]);
}

/** Switches the limiter to the database cache store so its keys can be read from the `cache` table. */
function useDatabaseLimiter(): void
{
    config(['cache.default' => 'database', 'cache.limiter' => 'database']);
    // The named limiters (sync, auth) were registered on the old instance at boot; carry them over.
    $limiters = (fn () => $this->limiters)->call(app(CacheRateLimiter::class));
    app()->forgetInstance(CacheRateLimiter::class);
    RateLimiter::clearResolvedInstances();
    $fresh = app(CacheRateLimiter::class);
    foreach ($limiters as $name => $callback) {
        $fresh->for($name, $callback);
    }
    test()->cleanupFirst(fn () => test()->fx()->table('cache')->delete());
    test()->fx()->table('cache')->delete();
}

/** @return list<string> every key the limiter wrote */
function limiterKeys(): array
{
    return test()->fx()->table('cache')->pluck('key')->all();
}

dataset('code endpoints', [
    'registration' => [fn (string $ip) => registerFrom($ip)],
    'support exchange' => [fn (string $ip) => exchangeFrom($ip)],
]);

test('addresses inside one IPv6 /64 share one per-address budget', function (Closure $attempt) {
    for ($i = 1; $i <= 5; $i++) {
        $attempt("2001:db8:aa:1::{$i}")->assertStatus(401);
    }
    $attempt('2001:db8:aa:1:ffff:ffff:ffff:fffe')->assertStatus(429)->assertJsonPath('error', 'too_many_attempts');

    // The neighbouring /64 and an IPv4 address keep their own budgets.
    $attempt('2001:db8:aa:2::1')->assertStatus(401);
    $attempt('192.0.2.10')->assertStatus(401);
})->with('code endpoints');

test('an IPv4-mapped IPv6 address shares the budget of its IPv4 address', function (Closure $attempt) {
    for ($i = 0; $i < 5; $i++) {
        $attempt('192.0.2.77')->assertStatus(401);
    }
    $attempt('::ffff:192.0.2.77')->assertStatus(429);
})->with('code endpoints');

test('a global cap per minute refuses every caller once reached, whatever the address and code', function (string $endpoint, Closure $attempt) {
    config(["identity.global_attempts_per_minute.{$endpoint}" => 4]);

    for ($i = 0; $i < 4; $i++) {
        $attempt("198.51.100.{$i}")->assertStatus(401);
    }
    $attempt('203.0.113.1')->assertStatus(429)->assertJsonPath('error', 'too_many_attempts');

    // A minute later the cap has passed.
    $this->travel(61)->seconds();
    $attempt('203.0.113.2')->assertStatus(401);
})->with([
    'registration' => ['registration', fn (string $ip) => registerFrom($ip)],
    'support exchange' => ['support_exchange', fn (string $ip) => exchangeFrom($ip)],
]);

test('requests already refused by the per-address limit do not spend the global cap', function () {
    config(['identity.global_attempts_per_minute.registration' => 6]);

    for ($i = 0; $i < 12; $i++) {
        registerFrom('198.51.100.200');
    }

    // Five failures spent five of six; the seven refusals after them spent nothing.
    registerFrom('203.0.113.50')->assertStatus(401);
    registerFrom('203.0.113.51')->assertStatus(429);
});

test('a successful registration is counted against the global cap like a failure', function () {
    config(['identity.global_attempts_per_minute.registration' => 1]);
    $fixture = makeRegistrationFixture();
    $deviceId = (string) Str::uuid();

    $this->postJson('/api/devices/register', [
        'phone' => $fixture['phone'], 'activation_code' => $fixture['plainCode'], 'device_id' => $deviceId,
    ])->assertOk();
    registerFrom('203.0.113.60')->assertStatus(429);

    $this->fx()->table('activation_codes')->where('id', $fixture['codeId'])->update(['used_by_device_id' => null]);
    $this->fx()->table('device')->where('id', $deviceId)->delete();
    $this->fx()->table('audit_log')->where('org_id', $fixture['orgId'])->delete();
});

test('the registration limiter keys hold neither the submitted code nor its plain SHA-256', function () {
    useDatabaseLimiter();
    $fixture = makeRegistrationFixture();
    $wrong = ActivationCode::generate();

    // A right code with a wrong phone, and a wrong code with the right phone.
    registerFrom('192.0.2.1', '+201099999999', $fixture['plainCode'])->assertStatus(401);
    registerFrom('192.0.2.1', $fixture['phone'], $wrong)->assertStatus(401);

    $keys = implode("\n", limiterKeys());
    expect($keys)->toContain('device-register:');
    foreach ([$fixture['plainCode'], $wrong] as $code) {
        expect($keys)->not->toContain($code)
            ->and($keys)->not->toContain(ActivationCode::hash($code))
            ->and($keys)->not->toContain(strtolower($code));
    }
});

test('the support exchange limiter keys hold neither the submitted code nor its plain SHA-256', function () {
    useDatabaseLimiter();
    $code = ActivationCode::generate();

    exchangeFrom('192.0.2.2', $code)->assertStatus(401);

    $keys = implode("\n", limiterKeys());
    expect($keys)->toContain('support-exchange:')
        ->and($keys)->not->toContain($code)
        ->and($keys)->not->toContain(hash('sha256', $code));
});

test('the owner recovery limiter keys hold neither the submitted code nor its plain SHA-256', function () {
    useDatabaseLimiter();
    $org = IdentityHarness::org();
    $code = ActivationCode::generate();

    IdentityHarness::send($org, 'POST', '/api/auth/owner-recovery', [
        'phone' => $org['ownerPhone'], 'code' => $code, 'username' => 'owner', 'password' => 'a new owner password',
    ])->assertStatus(401);

    $keys = implode("\n", limiterKeys());
    expect($keys)->toContain('owner-recovery:')
        ->and($keys)->not->toContain($code)
        ->and($keys)->not->toContain(ActivationCode::hash($code));
});

test('the same code still meets its own per-code budget under the keyed hash, from any address', function (string $endpoint) {
    $code = ActivationCode::generate();
    $attempt = fn (string $ip) => $endpoint === 'registration' ? registerFrom($ip, null, $code) : exchangeFrom($ip, $code);

    for ($i = 0; $i < 5; $i++) {
        $attempt("198.51.100.{$i}")->assertStatus(401);
    }
    $attempt('203.0.113.99')->assertStatus(429);
})->with(['registration', 'support_exchange']);

test('a disabled clinic does not consume the activation code, and the code works once the clinic is enabled', function () {
    $fixture = makeRegistrationFixture();
    $this->fx()->table('organizations')->where('id', $fixture['orgId'])->update(['disabled_at' => now()->toIso8601String(), 'disabled_reason' => 'audit']);
    $deviceId = (string) Str::uuid();
    $this->cleanupFirst(function () use ($fixture, $deviceId) {
        $this->fx()->table('organizations')->where('id', $fixture['orgId'])->update(['disabled_at' => null, 'disabled_reason' => null]);
        $this->fx()->table('activation_codes')->where('id', $fixture['codeId'])->update(['used_by_device_id' => null]);
        $this->fx()->table('device')->where('id', $deviceId)->delete();
        $this->fx()->table('audit_log')->where('org_id', $fixture['orgId'])->delete();
    });
    $body = ['phone' => $fixture['phone'], 'activation_code' => $fixture['plainCode'], 'device_id' => $deviceId];

    $this->postJson('/api/devices/register', $body)->assertStatus(403)->assertJsonPath('error', 'org_disabled');
    expect($this->fx()->table('activation_codes')->where('id', $fixture['codeId'])->value('used_at'))->toBeNull();

    $this->fx()->table('organizations')->where('id', $fixture['orgId'])->update(['disabled_at' => null, 'disabled_reason' => null]);
    $this->postJson('/api/devices/register', $body)->assertOk();
});

test('a support exchange code cannot be redeemed by a caller holding a clinic token, and a malformed key spends the budget', function () {
    $org = IdentityHarness::org();

    // A clinic (non-support) bearer does not change the outcome: the code decides.
    $this->withToken($org['token'])->postJson('/api/support/exchange', [
        'exchange_code' => ActivationCode::generate(), 'device_public_key' => TestKey::make()->jwk,
    ])->assertStatus(401)->assertJsonPath('error', 'registration_failed');

    expect(Es256::isPublicJwk(['kty' => 'EC']))->toBeFalse();
    for ($i = 0; $i < 5; $i++) {
        $this->flushHeaders();
        $this->withHeaders(['X-Forwarded-For' => '192.0.2.150'])->postJson('/api/support/exchange', [
            'exchange_code' => ActivationCode::generate(), 'device_public_key' => ['kty' => 'EC'],
        ])->assertStatus(401);
    }
    $this->flushHeaders();
    exchangeFrom('192.0.2.150')->assertStatus(429);
    expect($this->fx()->table('device')->where('kind', 'support')->where('org_id', $org['orgId'])->exists())->toBeFalse();
});

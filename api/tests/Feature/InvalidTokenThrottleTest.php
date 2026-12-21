<?php

use App\Support\RateLimitKey;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Requests whose bearer token resolves to nothing are counted per client
 * address (IPv4, or the IPv6 /64), whatever token they send, so rotating
 * made-up tokens no longer gets a fresh budget each time. Past the limit the
 * address gets 429 before any token lookup, for a minute.
 */
beforeEach(function () {
    RateLimiter::clear(RateLimitKey::address('invalid-token', '127.0.0.1'));
    RateLimiter::clear(RateLimitKey::address('invalid-token', '192.0.2.10'));
});

afterEach(function () {
    RateLimiter::clear(RateLimitKey::address('invalid-token', '127.0.0.1'));
    RateLimiter::clear(RateLimitKey::address('invalid-token', '192.0.2.10'));
});

test('made-up tokens from one address are refused with 429 once past the limit, each a different token', function () {
    for ($i = 0; $i < 120; $i++) {
        $this->withToken($i.'|made-up-token-'.$i)->getJson('/api/sync/pull')->assertStatus(401);
    }

    $this->withToken('999|another-made-up-token')->getJson('/api/sync/pull')
        ->assertStatus(429)->assertJson(['error' => 'too_many_attempts']);
    // A request with no token at all counts the same way.
    $this->flushHeaders();
    $this->getJson('/api/sync/pull')->assertStatus(429);
});

test('a valid token is not counted, and another address keeps its own budget', function () {
    $credential = makeAuthenticatedDevice();
    for ($i = 0; $i < 50; $i++) {
        $this->withToken($credential['token'])->getJson('/api/sync/pull')->assertOk();
    }
    expect(RateLimiter::attempts(RateLimitKey::address('invalid-token', '127.0.0.1')))->toBe(0);

    for ($i = 0; $i < 120; $i++) {
        $this->withToken($i.'|made-up')->getJson('/api/sync/pull');
    }
    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.10'])->withToken('1|made-up')->getJson('/api/sync/pull')->assertStatus(401);
});

<?php

use App\Support\RateLimitKey;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Requests whose bearer token resolves to nothing are counted per client
 * address (IPv4, or the IPv6 /64), whatever token they send, so rotating
 * made-up tokens no longer gets a fresh budget each time. Past the limit such
 * requests get 429 for a minute; a valid token from the same address is
 * never refused by it.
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
        ->assertStatus(429)->assertJson(['error' => 'too_many_attempts', 'token_state' => 'unrecognized']);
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
    $this->withToken('121|made-up')->getJson('/api/sync/pull')->assertStatus(429);
    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.10'])->withToken('1|made-up')->getJson('/api/sync/pull')->assertStatus(401);
});

test('a valid token from an address past the limit still gets through: the limit never locks a clinic out', function () {
    $credential = makeAuthenticatedDevice();
    for ($i = 0; $i < 121; $i++) {
        $this->withToken($i.'|made-up')->getJson('/api/sync/pull');
    }
    $this->withToken('999|made-up')->getJson('/api/sync/pull')->assertStatus(429);

    $this->withToken($credential['token'])->getJson('/api/sync/pull')->assertOk();
});

test('addresses of one IPv6 /64 share one budget, and another /64 keeps its own', function () {
    $key = RateLimitKey::address('invalid-token', '2001:db8:aa:1::1');
    $this->beforeApplicationDestroyed(fn () => RateLimiter::clear($key));
    RateLimiter::clear($key);
    // 120 made-up tokens, each from a different address of the same /64.
    for ($i = 0; $i < 120; $i++) {
        $this->withServerVariables(['REMOTE_ADDR' => sprintf('2001:db8:aa:1::%x', $i + 1)])
            ->withToken($i.'|made-up')->getJson('/api/sync/pull')->assertStatus(401);
    }
    $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:aa:1:ffff:ffff:ffff:ffff'])
        ->withToken('999|made-up')->getJson('/api/sync/pull')->assertStatus(429);
    $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:aa:2::1'])
        ->withToken('999|made-up')->getJson('/api/sync/pull')->assertStatus(401);
    RateLimiter::clear(RateLimitKey::address('invalid-token', '2001:db8:aa:2::1'));
});

test('the address budget comes back once its minute has passed', function () {
    for ($i = 0; $i < 120; $i++) {
        $this->withToken($i.'|made-up')->getJson('/api/sync/pull');
    }
    $this->withToken('999|made-up')->getJson('/api/sync/pull')->assertStatus(429);

    $this->travel(61)->seconds();
    $this->withToken('1000|made-up')->getJson('/api/sync/pull')->assertStatus(401);
});

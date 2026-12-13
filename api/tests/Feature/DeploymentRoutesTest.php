<?php

use App\Models\Device;
use Illuminate\Support\Str;

/**
 * Deployment-only routes: GET /api/user is gone, and GET /api/isolation-probe
 * answers only when config('deployment.isolation_probe') enables it (the
 * production env templates leave it off), behind throttle:sync.
 */
function probeOrgToken(): string
{
    $test = test();
    $orgId = $test->makeOrganization('probe-'.Str::random(6));
    $locationId = $test->makeLocation($orgId);
    $membershipId = $test->makeMembership($test->makeUser('probe-owner'), $orgId, ['role' => 'owner']);
    $deviceId = $test->makeDevice($orgId, $locationId, $membershipId);

    return (new Device(['id' => $deviceId]))->createToken('probe-device', ['membership:'.$membershipId])->plainTextToken;
}

test('GET /api/user is not a route, with or without a valid token', function () {
    $this->getJson('/api/user')->assertNotFound();
    $this->withToken(probeOrgToken())->getJson('/api/user')->assertNotFound();
});

test('with the probe disabled it answers 404 to every caller, before any token check', function () {
    config(['deployment.isolation_probe' => false]);
    $token = probeOrgToken();
    $unknownRoute = $this->getJson('/api/no-such-route')->assertNotFound()->json();

    $this->getJson('/api/isolation-probe')->assertNotFound()->assertExactJson($unknownRoute);
    $this->withToken('1|not-a-token')->getJson('/api/isolation-probe')->assertNotFound()->assertExactJson($unknownRoute);
    $this->withToken($token)->getJson('/api/isolation-probe')->assertNotFound()->assertExactJson($unknownRoute);
});

test('the probe is off unless its environment flag turns it on', function () {
    $config = require base_path('config/deployment.php');
    expect(array_key_exists('isolation_probe', $config))->toBeTrue();

    $previous = getenv('ISOLATION_PROBE_ENABLED');
    putenv('ISOLATION_PROBE_ENABLED');
    unset($_ENV['ISOLATION_PROBE_ENABLED'], $_SERVER['ISOLATION_PROBE_ENABLED']);
    try {
        expect((require base_path('config/deployment.php'))['isolation_probe'])->toBeFalse();
    } finally {
        if ($previous !== false) {
            putenv('ISOLATION_PROBE_ENABLED='.$previous);
            $_ENV['ISOLATION_PROBE_ENABLED'] = $_SERVER['ISOLATION_PROBE_ENABLED'] = $previous;
        }
    }

    $bootstrap = file_get_contents(base_path('../deploy/bootstrap.sh'));
    expect(preg_match('/^ISOLATION_PROBE_ENABLED=false"?$/m', $bootstrap))->toBe(1);
});

test('with the probe enabled it is throttled like sync, per token', function () {
    config(['deployment.isolation_probe' => true]);
    $token = probeOrgToken();

    for ($i = 0; $i < 120; $i++) {
        $this->withToken($token)->getJson('/api/isolation-probe')->assertOk();
    }
    $this->withToken($token)->getJson('/api/isolation-probe')->assertStatus(429);
    $this->withToken(probeOrgToken())->getJson('/api/isolation-probe')->assertOk();
});

test('the deploy kit keeps row data (hashes included) out of the PostgreSQL error log', function () {
    $bootstrap = file_get_contents(base_path('../deploy/bootstrap.sh'));
    $selftest = file_get_contents(base_path('../deploy/selftest.sh'));

    expect($bootstrap)->toContain("ALTER SYSTEM SET log_error_verbosity = 'terse'")
        ->and($selftest)->toContain('SHOW log_error_verbosity')->toContain('== terse');
});

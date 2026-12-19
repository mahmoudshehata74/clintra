<?php

use App\Support\ActivationCode;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * Failed registrations per organization (App\Http\Controllers\DeviceRegistrationController).
 * They are counted and reported, never used to refuse: the 79-bit activation
 * code is what stops guessing, and a per-organization lockout let anyone who
 * knows an owner's phone block that clinic's registration for a day. The org
 * is resolved server-side from the phone or code (resolve_registration_org),
 * never from anything the caller merely claims.
 */
function attemptRegistrationWithFakeSource(array $fixture, string $fakeIp): TestResponse
{
    return test()->withHeaders(['X-Forwarded-For' => $fakeIp])->postJson('/api/devices/register', [
        'phone' => $fixture['phone'],
        // A fresh, real-format, never-issued code every call, so the
        // per-code limiter never trips on its own here.
        'activation_code' => ActivationCode::generate(),
        'device_id' => (string) Str::uuid(),
    ]);
}

beforeEach(function () {
    config(['deployment.trusted_proxies' => ['127.0.0.1']]);
    RateLimiter::clear('device-register:ip:127.0.0.1');
});

/**
 * A real, successful POST /api/devices/register writes rows
 * (device/activation_codes.used_by_device_id/audit_log) that
 * makeRegistrationFixture()'s own fixture tracking never sees.
 */
function cleanupSuccessfulRegistration(string $orgId, string $codeId, string $deviceId): void
{
    test()->fx()->table('activation_codes')->where('id', $codeId)->update(['used_by_device_id' => null]);
    test()->fx()->table('device')->where('id', $deviceId)->delete();
    test()->fx()->table('audit_log')->where('org_id', $orgId)->delete();
}

test('thirty-one failed attempts against a known owner phone do not lock the clinic out of registration', function () {
    $fixture = makeRegistrationFixture();

    for ($i = 0; $i < 31; $i++) {
        attemptRegistrationWithFakeSource($fixture, "10.0.0.{$i}")->assertStatus(401)
            ->assertJsonPath('error', 'registration_failed');
    }

    // The clinic's real device, with its real code, from yet another address.
    $deviceId = (string) Str::uuid();
    test()->withHeaders(['X-Forwarded-For' => '10.0.0.99'])->postJson('/api/devices/register', [
        'phone' => $fixture['phone'],
        'activation_code' => $fixture['plainCode'],
        'device_id' => $deviceId,
    ])->assertOk();

    cleanupSuccessfulRegistration($fixture['orgId'], $fixture['codeId'], $deviceId);
});

test('a legitimate install-day sequence of several successful registrations for one org is never refused', function () {
    $fixture = makeRegistrationFixture();
    $registered = [];

    for ($i = 0; $i < 6; $i++) {
        $code = ActivationCode::generate();
        $codeId = test()->makeActivationCode($fixture['orgId'], $fixture['locationId'], $code);
        $deviceId = (string) Str::uuid();

        test()->postJson('/api/devices/register', [
            'phone' => $fixture['phone'],
            'activation_code' => $code,
            'device_id' => $deviceId,
        ])->assertOk();
        $registered[] = [$codeId, $deviceId];
    }

    foreach ($registered as [$codeId, $deviceId]) {
        cleanupSuccessfulRegistration($fixture['orgId'], $codeId, $deviceId);
    }
});

test('more than thirty failures for one organization in a day log one warning with the org id, never the phone or a code', function () {
    $fixture = makeRegistrationFixture();
    $codes = [];
    Log::spy();

    for ($i = 0; $i < 30; $i++) {
        attemptRegistrationWithFakeSource($fixture, "10.0.4.{$i}")->assertStatus(401);
    }
    Log::shouldNotHaveReceived('warning');

    for ($i = 30; $i < 34; $i++) {
        $code = ActivationCode::generate();
        $codes[] = $code;
        test()->withHeaders(['X-Forwarded-For' => "10.0.4.{$i}"])->postJson('/api/devices/register', [
            'phone' => $fixture['phone'], 'activation_code' => $code, 'device_id' => (string) Str::uuid(),
        ])->assertStatus(401);
    }

    Log::shouldHaveReceived('warning')->withArgs(function (string $message, array $context) use ($fixture, $codes) {
        $logged = $message.json_encode($context);
        foreach ([...$codes, $fixture['plainCode'], $fixture['phone'], substr($fixture['phone'], 3)] as $secret) {
            if (str_contains($logged, $secret)) {
                return false;
            }
        }

        return $message === 'registration_org_failures' && $context['org_id'] === $fixture['orgId'];
    })->once();
});

test('a failure whose phone and code resolve no organization is still refused generically and counts for no clinic', function () {
    Log::spy();

    for ($i = 0; $i < 3; $i++) {
        $this->withHeaders(['X-Forwarded-For' => "10.0.5.{$i}"])->postJson('/api/devices/register', [
            'phone' => '+201099999999', 'activation_code' => ActivationCode::generate(), 'device_id' => (string) Str::uuid(),
        ])->assertStatus(401)->assertJsonPath('error', 'registration_failed');
    }

    Log::shouldNotHaveReceived('warning');
});

<?php

use Illuminate\Support\Facades\DB;

/**
 * Audit probe 3.9: two devices of one clinic, offline, both write the same
 * slot (a day_state row: one per doctor, branch and date), and one device's
 * clock is hostile. The server never ranks writes by a device's clock:
 * arrival order decides (SyncPushTest), a future created_at is `failed` (the
 * device retries once its clock is right, then meets the slot taken), and
 * each device's observed skew is kept on its own row (device.clock_skew_ms).
 */

function skewDayFixture(): array
{
    $credential = makeAuthenticatedDevice();
    $practitionerId = test()->makePractitioner($credential['orgId'], test()->makeSpecialtyTemplate(null));
    $date = now()->addDays(3)->format('Y-m-d');
    test()->cleanupFirst(function () use ($practitionerId, $date) {
        $ids = test()->fx()->table('day_state')->where('practitioner_id', $practitionerId)->where('date', $date)->pluck('id')->all();
        test()->fx()->table('sync_ledger')->whereIn('entity_id', $ids)->delete();
        test()->fx()->table('audit_log')->whereIn('entity_id', $ids)->delete();
        test()->fx()->table('day_state')->whereIn('id', $ids)->delete();
    });

    return [$credential, secondDeviceToken($credential), $practitionerId, $date];
}

function skewOf(string $token): ?int
{
    $deviceId = DB::connection('pgsql_fixtures')->table('personal_access_tokens')
        ->where('id', (int) explode('|', $token)[0])->value('tokenable_id');

    return DB::connection('pgsql_fixtures')->table('device')->where('id', $deviceId)->value('clock_skew_ms');
}

test('a device whose clock runs an hour slow cannot take a slot another device already holds', function () {
    [$credential, $slowToken, $practitionerId, $date] = skewDayFixture();
    $first = dayStateOp($practitionerId, $credential['locationId'], $date, ['delay_minutes' => 15]);
    $slow = dayStateOp($practitionerId, $credential['locationId'], $date,
        ['created_at' => now()->subHour()->toIso8601String(), 'delay_minutes' => 5]);

    pushOps($credential['token'], [$first])->assertOk()->assertJsonPath('results.0.status', 'accepted');
    $result = pushOps($slowToken, [$slow])->assertOk()->json('results.0');

    expect($result)->toMatchArray(['status' => 'rejected', 'reason' => 'conflict_slot_taken']);
    $rows = test()->fx()->table('day_state')->where('practitioner_id', $practitionerId)->where('date', $date)->get();
    expect($rows)->toHaveCount(1)->and((int) $rows[0]->delay_minutes)->toBe(15);
    // The slow device's skew is on its own row, about an hour behind; the first device's stays near zero.
    expect(skewOf($slowToken))->toBeLessThan(-3_500_000);
    expect(abs(skewOf($credential['token'])))->toBeLessThan(60_000);
});

test('a device whose clock runs ahead is refused until its clock is right, then meets the slot taken', function () {
    [$credential, $fastToken, $practitionerId, $date] = skewDayFixture();
    $ahead = dayStateOp($practitionerId, $credential['locationId'], $date,
        ['created_at' => now()->addMinutes(30)->toIso8601String(), 'delay_minutes' => 30]);
    $other = dayStateOp($practitionerId, $credential['locationId'], $date, ['delay_minutes' => 10]);

    pushOps($fastToken, [$ahead])->assertOk()
        ->assertJson(['results' => [['op_id' => $ahead['op_id'], 'status' => 'failed', 'reason' => 'future_dated_created_at']]]);
    pushOps($credential['token'], [$other])->assertOk()->assertJsonPath('results.0.status', 'accepted');
    // The same op once the clock is right: retried, it no longer wins anything.
    $retried = [...$ahead, 'created_at' => now()->toIso8601String()];
    expect(pushOps($fastToken, [$retried])->assertOk()->json('results.0'))->toMatchArray(['status' => 'rejected', 'reason' => 'conflict_slot_taken']);
    $rows = test()->fx()->table('day_state')->where('practitioner_id', $practitionerId)->where('date', $date)->get();
    expect($rows)->toHaveCount(1)->and((int) $rows[0]->delay_minutes)->toBe(10);
});

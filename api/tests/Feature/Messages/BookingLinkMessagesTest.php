<?php

use App\Support\Messages\FakeMessageProvider;
use App\Support\Messages\MessageWorker;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/** One morning booking with fresh branch data and both booking messages enabled. */
function blClinic(string $bookedAt, string $mode = 'slots'): array
{
    $clinic = amClinic($bookedAt, '2026-12-29 11:00', ['enabled' => true, 'turn' => true, 'confirmation' => true]);
    $test = test();
    $orgId = $clinic['orgId'];
    $doctor = $clinic['practitioner'];
    $device = $clinic['credential'];
    $test->cleanupFirst(function () use ($orgId, $doctor) {
        $fx = test()->fx();
        $fx->table('messages')->where('org_id', $orgId)->delete();
        $fx->table('turn_settings')->where('org_id', $orgId)->delete();
        $fx->table('device_syncs')->where('org_id', $orgId)->delete();
        $fx->table('schedules')->where('practitioner_id', $doctor)->delete();
    });
    $test->fx()->table('schedules')->insert(['id' => (string) Str::uuid(), 'practitioner_id' => $doctor,
        'location_id' => $device['locationId'], 'weekday' => 2, 'start_time' => '11:00', 'end_time' => '15:00', 'mode' => $mode]);
    $test->fx()->table('device_syncs')->insert(['device_id' => $device['deviceId'], 'org_id' => $orgId,
        'location_id' => $device['locationId'], 'synced_at' => Carbon::parse($bookedAt, 'Africa/Cairo')->toIso8601String()]);
    if ($mode === 'queue') {
        $test->fx()->table('visits')->where('id', $clinic['visit'])->update(['scheduled_at' => null]);
    }
    FakeMessageProvider::$unsupported = [];

    return $clinic;
}

function blRun(array $clinic, string $time, bool $fresh = true): void
{
    $at = Carbon::parse($time, 'Africa/Cairo');
    test()->travelTo($at);
    if ($fresh) {
        test()->fx()->table('device_syncs')->where('org_id', $clinic['orgId'])->update(['synced_at' => $at->toIso8601String()]);
    }
    app(MessageWorker::class)->runOnce();
}

function blRecordConfirmation(array $clinic, string $time, bool $markedSent): void
{
    $at = Carbon::parse($time, 'Africa/Cairo')->toIso8601String();
    test()->fx()->table('messages')->insert(['id' => (string) Str::uuid(), 'org_id' => $clinic['orgId'],
        'location_id' => $clinic['credential']['locationId'], 'patient_id' => $clinic['patient'], 'visit_id' => $clinic['visit'],
        'template_key' => 'booking_confirmation', 'channel' => 'whatsapp', 'phone' => '+201005550143',
        'body' => 'تأكيد حجز تجريبي', 'created_by' => $clinic['credential']['membershipId'],
        'attempted_at' => $at, 'marked_sent_at' => $markedSent ? $at : null, 'created_at' => $at]);
}

test('a queue booking made at 22:00 for tomorrow gets one link on the visit day', function () {
    $clinic = blClinic('2026-12-28 22:00', 'queue');
    blRun($clinic, '2026-12-28 22:03');
    expect(amRows($clinic))->toBe([]);

    blRun($clinic, '2026-12-29 08:59');
    expect(FakeMessageProvider::$sent)->toBe([]);
    blRun($clinic, '2026-12-29 09:00');
    blRun($clinic, '2026-12-29 09:01');

    expect(array_column(FakeMessageProvider::$sent, 'kind'))->toBe(['turn_link']);
    expect(array_column(amRows($clinic), 'template_key'))->toBe(['turn_link']);
});

test('an 11:00 slot booked at 22:00 gets a turn link when the confirmation misses its window', function () {
    $clinic = blClinic('2026-12-28 22:00');
    blRun($clinic, '2026-12-28 22:03');
    expect(amRows($clinic)[0])->toMatchArray(['template_key' => 'booking_confirmation', 'status' => 'queued']);
    expect(FakeMessageProvider::$sent)->toBe([]);

    blRun($clinic, '2026-12-29 09:00');
    expect(array_column(FakeMessageProvider::$sent, 'kind'))->toBe(['turn_link']);
    blRun($clinic, '2026-12-29 10:00');
    blRun($clinic, '2026-12-29 10:01');

    $rows = collect(amRows($clinic))->keyBy('template_key');
    expect($rows['booking_confirmation'])->toMatchArray(['status' => 'skipped', 'reason' => 'too_late']);
    expect(array_column(FakeMessageProvider::$sent, 'kind'))->toBe(['turn_link']);
    expect($rows['turn_link'])->toMatchArray(['status' => 'sent']);
});

test('a booking made at 14:00 for tomorrow gets its confirmation only', function (string $mode) {
    $clinic = blClinic('2026-12-28 14:00', $mode);
    blRun($clinic, '2026-12-28 14:03');
    blRun($clinic, '2026-12-29 09:00');
    blRun($clinic, '2026-12-29 10:00');

    expect(array_column(FakeMessageProvider::$sent, 'kind'))->toBe(['booking_confirmation']);
    expect(array_column(amRows($clinic), 'template_key'))->toBe(['booking_confirmation']);
})->with(['queue', 'slots']);

test('a queued confirmation that can still go at 10:00 keeps the turn link from being queued', function () {
    $clinic = blClinic('2026-12-28 22:00');
    $this->fx()->table('visits')->where('id', $clinic['visit'])->update(['scheduled_at' => '2026-12-29T13:00:00+02:00']);
    blRun($clinic, '2026-12-28 22:03');
    blRun($clinic, '2026-12-29 09:00');
    expect(array_column(amRows($clinic), 'template_key'))->toBe(['booking_confirmation']);
    expect(FakeMessageProvider::$sent)->toBe([]);

    blRun($clinic, '2026-12-29 10:00');
    blRun($clinic, '2026-12-29 10:01');
    expect(array_column(FakeMessageProvider::$sent, 'kind'))->toBe(['booking_confirmation']);
    expect(array_column(amRows($clinic), 'template_key'))->toBe(['booking_confirmation']);
});

test('a front-desk confirmation marked sent the evening before covers this booking', function (bool $markedSent) {
    $clinic = blClinic('2026-12-28 22:00', 'queue');
    blRecordConfirmation($clinic, '2026-12-28 22:05', $markedSent);
    blRun($clinic, '2026-12-29 09:00');

    $expected = $markedSent ? [] : ['turn_link'];
    expect(array_column(FakeMessageProvider::$sent, 'kind'))->toBe($expected);
    expect(array_column(amRows($clinic), 'template_key'))->toBe($expected);
})->with(['marked sent' => [true], 'only opened' => [false]]);

test('a confirmation recorded after enqueue stops the fallback at claim only when marked sent', function (bool $markedSent) {
    $clinic = blClinic('2026-12-28 22:00', 'queue');
    blRun($clinic, '2026-12-29 08:59');
    expect(amRows($clinic)[0])->toMatchArray(['template_key' => 'turn_link', 'status' => 'queued']);

    blRecordConfirmation($clinic, '2026-12-29 08:59', $markedSent);
    blRun($clinic, '2026-12-29 09:00');

    $expected = $markedSent ? ['status' => 'skipped', 'reason' => 'sent_by_clinic'] : ['status' => 'sent', 'reason' => null];
    expect(amRows($clinic)[0])->toMatchArray($expected);
    expect(array_column(FakeMessageProvider::$sent, 'kind'))->toBe($markedSent ? [] : ['turn_link']);
})->with(['marked sent' => [true], 'only opened' => [false]]);

test('a confirmation from an earlier booking does not cover a reused slot', function () {
    $clinic = blClinic('2026-12-28 14:00', 'queue');
    blRecordConfirmation($clinic, '2026-12-28 14:05', true);
    $this->fx()->table('visits')->where('id', $clinic['visit'])->update(['created_at' => '2026-12-28T22:00:00+02:00']);

    blRun($clinic, '2026-12-29 09:00');

    expect(array_column(FakeMessageProvider::$sent, 'kind'))->toBe(['turn_link']);
    expect(amRows($clinic)[0])->toMatchArray(['template_key' => 'turn_link', 'status' => 'sent']);
});

test('turning confirmations on after the fallback sends does not send the link again', function () {
    $clinic = blClinic('2026-12-28 22:00');
    $this->fx()->table('clinic_message_settings')->where('org_id', $clinic['orgId'])->update(['confirmation' => false]);
    $this->fx()->table('visits')->where('id', $clinic['visit'])->update(['scheduled_at' => '2026-12-29T14:00:00+02:00']);
    blRun($clinic, '2026-12-29 09:00');
    expect(array_column(FakeMessageProvider::$sent, 'kind'))->toBe(['turn_link']);

    $this->fx()->table('clinic_message_settings')->where('org_id', $clinic['orgId'])->update(['confirmation' => true]);
    blRun($clinic, '2026-12-29 10:00');

    expect(array_column(FakeMessageProvider::$sent, 'kind'))->toBe(['turn_link']);
    expect(array_column(amRows($clinic), 'template_key'))->toBe(['turn_link']);
});

test('either turn switch prevents the booking link fallback', function (string $switch) {
    $clinic = blClinic('2026-12-28 22:00', 'queue');
    if ($switch === 'clinic') {
        $this->fx()->table('clinic_message_settings')->where('org_id', $clinic['orgId'])->update(['turn' => false]);
    } else {
        $this->fx()->table('turn_settings')->insert(['id' => (string) Str::uuid(), 'org_id' => $clinic['orgId'],
            'location_id' => $clinic['credential']['locationId'], 'enabled' => false,
            'updated_by' => $clinic['credential']['membershipId'], 'updated_at' => '2026-12-28T22:00:00+02:00']);
    }

    blRun($clinic, '2026-12-29 09:00');
    expect(amRows($clinic))->toBe([]);
    expect(FakeMessageProvider::$sent)->toBe([]);
})->with(['clinic', 'branch']);

test('a move to another day drops the old link and lets the new booking get its own', function () {
    $clinic = blClinic('2026-12-28 22:00', 'queue');
    blRun($clinic, '2026-12-29 08:59');
    $old = $clinic['visit'];
    expect(amRows($clinic)[0])->toMatchArray(['template_key' => 'turn_link', 'status' => 'queued']);
    $this->fx()->table('visits')->where('id', $old)->update(['status' => 'rescheduled', 'cancel_reason' => 'postpone']);
    $new = $this->makeVisit($clinic['orgId'], $clinic['credential']['locationId'], $clinic['practitioner'], $clinic['patient'],
        $clinic['credential']['membershipId'], ['visit_date' => '2026-12-30', 'scheduled_at' => null, 'rescheduled_from' => $old,
            'created_at' => '2026-12-29T08:59:00+02:00']);
    $this->fx()->table('schedules')->where('practitioner_id', $clinic['practitioner'])->update(['weekday' => 3]);
    blRun($clinic, '2026-12-29 09:02');
    expect(FakeMessageProvider::$sent)->toBe([]);

    blRun($clinic, '2026-12-30 09:00');
    // The confirmation was queued the day before but never reached its send window.
    blRun($clinic, '2026-12-30 10:00');
    $rows = collect(amRows($clinic))->where('template_key', 'turn_link')->keyBy('visit_id');
    expect($rows[$old])->toMatchArray(['status' => 'skipped', 'reason' => 'visit_changed']);
    expect($rows[$new])->toMatchArray(['status' => 'sent']);
    expect(array_column(FakeMessageProvider::$sent, 'kind'))->toBe(['turn_link']);
});

test('a booking at 00:30 gets its turn link for the evening still running', function () {
    $clinic = cdEvening('2026-12-31T22:33:00Z', [['booked', '2026-12-31T22:30:00Z', null]]);
    FakeMessageProvider::$unsupported = [];
    app(MessageWorker::class)->runOnce();

    expect(array_column(FakeMessageProvider::$sent, 'kind'))->toBe(['turn_link']);
    expect(amRows($clinic)[0])->toMatchArray(['visit_id' => $clinic['ids'][0], 'template_key' => 'turn_link', 'status' => 'sent']);
});

test('an offline turn link waits for a fresh sync and is sent once before the visit', function () {
    $clinic = blClinic('2026-12-28 22:00');
    blRun($clinic, '2026-12-29 09:00', fresh: false);
    $row = amRows($clinic)[0];
    expect($row)->toMatchArray(['template_key' => 'turn_link', 'status' => 'queued', 'claimed_at' => null, 'reason' => null]);
    expect(FakeMessageProvider::$sent)->toBe([]);

    blRun($clinic, '2026-12-29 09:12');
    blRun($clinic, '2026-12-29 09:13');
    expect(amRows($clinic))->toHaveCount(1);
    expect(amRows($clinic)[0])->toMatchArray(['id' => $row['id'], 'status' => 'sent']);
    expect(array_column(FakeMessageProvider::$sent, 'kind'))->toBe(['turn_link']);
});

test('a device registered to one branch can send a turn link for its clinic\'s other branch', function () {
    $clinic = blClinic('2026-12-28 22:00', 'queue');
    $branch = $this->makeLocation($clinic['orgId'], 'Another branch');
    $this->fx()->table('visits')->where('id', $clinic['visit'])->update(['location_id' => $branch]);
    $this->fx()->table('schedules')->where('practitioner_id', $clinic['practitioner'])->update(['location_id' => $branch]);

    blRun($clinic, '2026-12-29 09:00');
    blRun($clinic, '2026-12-29 09:01');
    expect(amRows($clinic))->toHaveCount(1);
    expect(amRows($clinic)[0])->toMatchArray(['status' => 'sent', 'location_id' => $branch]);
    expect(array_column(FakeMessageProvider::$sent, 'kind'))->toBe(['turn_link']);
});

test('the fallback depends on whether the confirmation could have reached the patient', function (string $reason, array $expected) {
    $clinic = blClinic('2026-12-28 14:00', 'queue');
    amEnqueue('2026-12-28 14:03');
    $this->fx()->table('auto_messages')->where('visit_id', $clinic['visit'])->update(['status' => 'failed', 'reason' => $reason]);
    blRun($clinic, '2026-12-29 09:00');
    blRun($clinic, '2026-12-29 09:01');

    expect(array_column(FakeMessageProvider::$sent, 'kind'))->toBe($expected);
    expect(array_column(amRows($clinic), 'template_key'))->toBe(['booking_confirmation', ...$expected]);
})->with([
    'lost response' => ['timeout', []],
    'claim interrupted' => ['unknown', []],
    'provider server error' => ['server', []],
    'worker error during send' => ['worker_error', []],
    'provider refused' => ['http', ['turn_link']],
]);

test('an offline turn link expires when a clinic comes back after the slot time', function () {
    $clinic = blClinic('2026-12-28 22:00');
    blRun($clinic, '2026-12-29 09:00', fresh: false);
    blRun($clinic, '2026-12-29 11:01');
    blRun($clinic, '2026-12-29 11:02');

    expect(amRows($clinic))->toHaveCount(1);
    expect(amRows($clinic)[0])->toMatchArray(['template_key' => 'turn_link', 'status' => 'skipped', 'reason' => 'too_late']);
    expect(FakeMessageProvider::$sent)->toBe([]);
});

test('an offline queue turn link expires at the clinic day boundary if the device never comes back', function () {
    $clinic = blClinic('2026-12-28 22:00', 'queue');
    blRun($clinic, '2026-12-29 09:00', fresh: false);
    blRun($clinic, '2026-12-30 05:59', fresh: false);
    expect(amRows($clinic)[0])->toMatchArray(['status' => 'queued', 'claimed_at' => null]);

    blRun($clinic, '2026-12-30 06:00', fresh: false);
    expect(amRows($clinic)[0])->toMatchArray(['status' => 'skipped', 'reason' => 'visit_changed']);
    blRun($clinic, '2026-12-30 08:00', fresh: false);
    expect(amRows($clinic))->toHaveCount(1);
    expect(amRows($clinic)[0])->toMatchArray(['status' => 'skipped', 'reason' => 'visit_changed']);
    expect(FakeMessageProvider::$sent)->toBe([]);
});

test('an offline turn link stops waiting when the visit is cancelled', function () {
    $clinic = blClinic('2026-12-28 22:00', 'queue');
    blRun($clinic, '2026-12-29 09:00', fresh: false);
    $this->fx()->table('visits')->where('id', $clinic['visit'])->update(['status' => 'cancelled', 'cancel_reason' => 'patient']);
    blRun($clinic, '2026-12-29 09:12', fresh: false);
    blRun($clinic, '2026-12-29 09:13');

    expect(amRows($clinic))->toHaveCount(1);
    expect(amRows($clinic)[0])->toMatchArray(['status' => 'skipped', 'reason' => 'visit_changed']);
    expect(FakeMessageProvider::$sent)->toBe([]);
});

test('a waiting offline turn link never holds back another clinic', function () {
    $offline = blClinic('2026-12-28 22:00', 'queue');
    blRun($offline, '2026-12-29 09:00', fresh: false);
    $online = blClinic('2026-12-28 22:00', 'queue');
    blRun($online, '2026-12-29 09:01');

    expect(amRows($online)[0])->toMatchArray(['status' => 'sent']);
    expect(amRows($offline)[0])->toMatchArray(['status' => 'queued', 'claimed_at' => null]);
    expect(array_column(FakeMessageProvider::$sent, 'kind'))->toBe(['turn_link']);

    blRun($offline, '2026-12-29 09:02');
    blRun($online, '2026-12-29 09:03');
    expect(amRows($offline))->toHaveCount(1);
    expect(amRows($online))->toHaveCount(1);
    expect(amRows($offline)[0])->toMatchArray(['status' => 'sent']);
    expect(array_column(FakeMessageProvider::$sent, 'kind'))->toBe(['turn_link', 'turn_link']);
});

test('the turn link for a 00:30 slot spells out both days of the night', function () {
    $clinic = cdEvening('2026-12-31T21:50:00Z', [['booked', '2026-12-31T21:45:00Z', '2026-12-31T22:30:00Z']]);
    $this->fx()->table('schedules')->where('practitioner_id', $clinic['doctor'])->update(['mode' => 'slots']);
    FakeMessageProvider::$unsupported = [];
    app(MessageWorker::class)->runOnce();
    app(MessageWorker::class)->runOnce();

    expect(array_column(FakeMessageProvider::$sent, 'kind'))->toBe(['turn_link']);
    expect(FakeMessageProvider::$sent[0]['parameters'][2])->toBe('12:30 بعد نص الليل (ليلة الخميس على الجمعة)');
});

<?php

use App\Support\Messages\FakeMessageProvider;
use App\Support\Messages\MessageWorker;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The clinic's day ends at 06:00 Cairo (START-5) on the server: SQL's
 * clinic_day() and clinic_time() on the shared cases, the turn's and the
 * messages' functions at 23:50, 00:30 and 06:00, the patient's words after
 * midnight, and a doctor's hours past midnight on push. Run under a Cairo and
 * a UTC session (PGTZ), as every Pest run of the gate.
 */
$clinicDayCases = json_decode(file_get_contents(__DIR__.'/../../../contract/clinic-day-cases.json'), true, 32, JSON_THROW_ON_ERROR);
$cdNamed = fn (array $cases) => array_combine(array_column($cases, 'name'), array_map(fn ($case) => [$case], $cases));

test('SQL clinic_day() of each shared instant', function (array $case) {
    expect(DB::connection('pgsql_owner')->selectOne('SELECT clinic_day(?::timestamptz)::text AS day', [$case['instant']])->day)->toBe($case['clinic_day']);
})->with($cdNamed($clinicDayCases['day_of']));

test('SQL clinic_time() of each shared clinic day and time', function (array $case) {
    $at = DB::connection('pgsql_owner')->selectOne("SELECT to_char(clinic_time(?::date, ?::time) AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS.MS\"Z\"') AS at",
        [$case['day'], $case['time']])->at;

    expect($at)->toBe($case['instant']);
})->with($cdNamed($clinicDayCases['instant_of']));

/**
 * An evening clinic on Thursday 31 December 2026: the doctor works 20:00 to 01:00 at the device's branch, queue mode,
 * the turn's messages on, a device synced a minute before `$at`. `$visits` are [status, created_at instant] on that
 * evening, positions in order. Every patient is invented.
 */
function cdEvening(string $at, array $visits, array $settings = []): array
{
    $test = test();
    config(['messages.enabled' => true, 'messages.provider' => 'fake', 'messages.link_base' => 'https://app.example.com']);
    FakeMessageProvider::$sent = [];
    $now = Carbon::parse($at);
    $test->travelTo($now);
    $credential = makeAuthenticatedDevice();
    $orgId = $credential['orgId'];
    $test->cleanupFirst(function () use ($orgId) {
        $fx = test()->fx();
        $fx->table('sync_ledger')->where('org_id', $orgId)->whereIn('entity', ['auto_messages', 'visit_links', 'messages', 'schedules', 'schedule_exceptions'])->delete();
        $fx->table('audit_log')->where('org_id', $orgId)->whereIn('entity', ['messages', 'schedules', 'schedule_exceptions'])->delete();
        $fx->table('schedule_exceptions')->whereIn('practitioner_id', $fx->table('practitioners')->where('org_id', $orgId)->pluck('id'))->delete();
        $fx->table('visit_links')->where('org_id', $orgId)->delete();
        $fx->table('auto_messages')->where('org_id', $orgId)->delete();
        $fx->table('clinic_message_settings')->where('org_id', $orgId)->delete();
        $fx->table('device_syncs')->where('org_id', $orgId)->delete();
        $fx->table('schedules')->whereIn('practitioner_id', $fx->table('practitioners')->where('org_id', $orgId)->pluck('id'))->delete();
    });
    $test->fx()->table('organizations')->where('id', $orgId)->update(['name' => 'عيادة السهرة التجريبية']);
    $test->fx()->table('locations')->where('id', $credential['locationId'])->update(['phone' => '+20221234567']);
    $doctor = $test->makePractitioner($orgId, $test->makeSpecialtyTemplate(null), 'د. سهير التجريبية');
    $test->fx()->table('schedules')->insert(['id' => (string) Str::uuid(), 'practitioner_id' => $doctor, 'location_id' => $credential['locationId'],
        'weekday' => 4, 'start_time' => '20:00', 'end_time' => '01:00', 'mode' => 'queue', 'slot_minutes' => 15]);
    $test->fx()->table('clinic_message_settings')->insert(array_merge(['org_id' => $orgId, 'enabled' => true, 'turn' => true, 'confirmation' => true], $settings));
    $test->fx()->table('device_syncs')->insert(['device_id' => $credential['deviceId'], 'org_id' => $orgId,
        'location_id' => $credential['locationId'], 'synced_at' => $now->copy()->subMinute()->toIso8601String()]);
    $ids = [];
    foreach ($visits as $i => [$status, $createdAt, $scheduledAt]) {
        $patient = $test->makePatient($orgId, 'مريض سهرة تجريبي '.($i + 1));
        $test->fx()->table('patients')->where('id', $patient)->update(['phone' => '+2010055502'.str_pad((string) $i, 2, '0', STR_PAD_LEFT)]);
        $ids[] = $test->makeVisit($orgId, $credential['locationId'], $doctor, $patient, $credential['membershipId'], [
            'visit_date' => '2026-12-31', 'position' => $i + 1, 'status' => $status, 'scheduled_at' => $scheduledAt, 'created_at' => $createdAt,
        ]);
    }

    return compact('credential', 'orgId', 'doctor', 'ids', 'now');
}

/** turn_candidates() at `$at`, as the worker reads it: this clinic's days only. */
function cdCandidates(array $clinic, string $at): array
{
    $all = json_decode((string) DB::connection('pgsql_worker')->selectOne('SELECT turn_candidates(?::timestamptz) AS c', [$at])->c, true) ?? [];

    return array_values(array_filter($all, fn (array $day) => array_intersect(array_column($day['visits'], 'id'), $clinic['ids']) !== []));
}

test('the evening\'s queue is the turn\'s day at 23:50 and at 00:30, not at 06:00, and its session starts at 20:00 on its own date', function () {
    $clinic = cdEvening('2026-12-31T21:50:00Z', [['booked', '2026-12-30T10:00:00Z', null], ['booked', '2026-12-30T10:05:00Z', null]]);

    foreach (['2026-12-31T21:50:00Z' => 1, '2026-12-31T22:30:00Z' => 1, '2027-01-01T04:00:00Z' => 0] as $at => $count) {
        $days = cdCandidates($clinic, $at);
        expect($days)->toHaveCount($count);
        if ($count === 1) {
            expect(Carbon::parse($days[0]['session_start'])->toIso8601ZuluString())->toBe('2026-12-31T18:00:00Z');
        }
    }
});

test('a session that starts after midnight starts on the next calendar date', function () {
    $clinic = cdEvening('2026-12-31T22:00:00Z', [['booked', '2026-12-30T10:00:00Z', null]]);
    $this->fx()->table('schedules')->where('practitioner_id', $clinic['doctor'])->update(['start_time' => '00:30', 'end_time' => '03:00']);

    expect(Carbon::parse(cdCandidates($clinic, '2026-12-31T22:00:00Z')[0]['session_start'])->toIso8601ZuluString())
        ->toBe('2026-12-31T22:30:00Z');
});

test('a queue booking at 00:20 for the evening still running gets its turn link at 00:30: it is the same clinic day', function () {
    $clinic = cdEvening('2026-12-31T22:30:00Z', [['booked', '2026-12-31T22:20:00Z', null]]);

    DB::connection('pgsql_worker')->selectOne('SELECT messages_enqueue(?::timestamptz) AS n', ['2026-12-31T22:30:00Z']);

    expect($this->fx()->table('auto_messages')->where('visit_id', $clinic['ids'][0])->pluck('template_key')->all())->toBe(['turn_link']);
});

test('a confirmation for 00:30 says the real date and which night, so nobody comes a day late', function () {
    // Booked on Wednesday for Thursday evening's session at 00:30 (Friday's date); sent on Thursday at 11:00.
    $clinic = cdEvening('2026-12-31T09:00:00Z', [['booked', '2026-12-30T10:00:00Z', '2026-12-31T22:30:00Z']], ['turn' => false]);
    $this->fx()->table('schedules')->where('practitioner_id', $clinic['doctor'])->update(['mode' => 'slots']);

    app(MessageWorker::class)->runOnce();
    app(MessageWorker::class)->runOnce();

    $sent = collect(FakeMessageProvider::$sent)->firstWhere('kind', 'booking_confirmation');
    expect($sent)->not->toBeNull()
        ->and(array_slice($sent['parameters'], 0, 3))->toBe(['عيادة السهرة التجريبية', 'الجمعة 1 يناير', '12:30 بعد نص الليل (ليلة الخميس على الجمعة)'])
        ->and(implode(' ', $sent['parameters']))->not->toContain('الخميس 31 ديسمبر')->not->toContain('مريض');
});

/** A push of one weekly-hours row of the doctor, as the device makes it. */
function cdPushSchedule(array $credential, string $doctor, string $location, string $start, string $end, int $weekday = 4): array
{
    $id = (string) Str::uuid();

    return test()->withToken($credential['token'])->postJson('/api/sync/push', ['ops' => [[
        'op_id' => (string) Str::uuid(), 'entity' => 'schedules', 'entity_id' => $id, 'action' => 'create',
        'payload' => ['id' => $id, 'practitioner_id' => $doctor, 'location_id' => $location, 'weekday' => $weekday,
            'start_time' => $start, 'end_time' => $end, 'mode' => 'slots', 'slot_minutes' => 30, 'max_capacity' => null,
            'resource_count' => 1, 'next_mode' => null, 'next_mode_from' => null],
        'created_at' => now()->toIso8601String(),
    ]]])->assertOk()->json('results.0');
}

test('hours past midnight are taken up to 06:00; an end equal to the start, or past 06:00, is refused', function () {
    $clinic = cdEvening('2026-12-31T10:00:00Z', []);

    expect(cdPushSchedule($clinic['credential'], $clinic['doctor'], $clinic['credential']['locationId'], '18:00', '06:00', 5)['status'])->toBe('accepted')
        ->and(cdPushSchedule($clinic['credential'], $clinic['doctor'], $clinic['credential']['locationId'], '20:00', '20:00', 6))
        ->toMatchArray(['status' => 'rejected', 'reason' => 'schedule_invalid'])
        ->and(cdPushSchedule($clinic['credential'], $clinic['doctor'], $clinic['credential']['locationId'], '20:00', '07:00', 0))
        ->toMatchArray(['status' => 'rejected', 'reason' => 'schedule_invalid']);
});

test('two sessions of one doctor may not overlap across midnight, in any branch', function () {
    $clinic = cdEvening('2026-12-31T10:00:00Z', []);
    $branch = $this->makeLocation($clinic['orgId'], 'فرع تاني تجريبي');

    // Thursday 20:00 to 01:00 is at the first branch already.
    expect(cdPushSchedule($clinic['credential'], $clinic['doctor'], $branch, '00:30', '03:00'))
        ->toMatchArray(['status' => 'rejected', 'reason' => 'schedule_overlap'])
        ->and(cdPushSchedule($clinic['credential'], $clinic['doctor'], $branch, '01:00', '03:00')['status'])->toBe('accepted')
        ->and(cdPushSchedule($clinic['credential'], $clinic['doctor'], $branch, '16:00', '20:00', 4)['status'])->toBe('accepted')
        ->and(cdPushSchedule($clinic['credential'], $clinic['doctor'], $branch, '19:00', '21:00', 4))
        ->toMatchArray(['status' => 'rejected', 'reason' => 'schedule_overlap']);
});

test('an update that leaves stored hours as they are is taken, even when they would overlap now; a change of them is checked', function () {
    $clinic = cdEvening('2026-12-31T10:00:00Z', []);
    $branch = $this->makeLocation($clinic['orgId'], 'فرع تالت تجريبي');
    // Stored before the rule, straight into the table: Thursday 23:00 to 02:00 at another branch, over 20:00 to 01:00.
    $id = (string) Str::uuid();
    $this->fx()->table('schedules')->insert(['id' => $id, 'practitioner_id' => $clinic['doctor'], 'location_id' => $branch,
        'weekday' => 4, 'start_time' => '23:00', 'end_time' => '02:00', 'mode' => 'slots', 'slot_minutes' => 30]);
    $update = fn (array $payload) => $this->withToken($clinic['credential']['token'])->postJson('/api/sync/push', ['ops' => [[
        'op_id' => (string) Str::uuid(), 'entity' => 'schedules', 'entity_id' => $id, 'action' => 'update', 'base_rev' => 1,
        // The device pushes the whole row.
        'payload' => array_merge(['id' => $id, 'practitioner_id' => $clinic['doctor'], 'location_id' => $branch, 'weekday' => 4,
            'start_time' => '23:00', 'end_time' => '02:00', 'mode' => 'queue', 'slot_minutes' => 30, 'max_capacity' => 20,
            'resource_count' => 1, 'next_mode' => null, 'next_mode_from' => null], $payload),
        'created_at' => now()->toIso8601String(),
    ]]])->assertOk()->json('results.0');

    expect($update([])['status'])->toBe('accepted')
        ->and($update(['start_time' => '22:30']))->toMatchArray(['status' => 'rejected', 'reason' => 'schedule_overlap']);
});

test('a day\'s own hours are held to the same rule on push: past midnight up to 06:00, never an end equal to the start', function () {
    $clinic = cdEvening('2026-12-31T10:00:00Z', []);
    $push = function (string $date, string $start, string $end) use ($clinic) {
        $id = (string) Str::uuid();

        return $this->withToken($clinic['credential']['token'])->postJson('/api/sync/push', ['ops' => [[
            'op_id' => (string) Str::uuid(), 'entity' => 'schedule_exceptions', 'entity_id' => $id, 'action' => 'create',
            'payload' => ['id' => $id, 'practitioner_id' => $clinic['doctor'], 'date' => $date, 'type' => 'shifted',
                'start_time' => $start, 'end_time' => $end, 'shift_minutes' => null],
            'created_at' => now()->toIso8601String(),
        ]]])->assertOk()->json('results.0');
    };

    expect($push('2027-01-07', '20:00', '01:00')['status'])->toBe('accepted')
        ->and($push('2027-01-08', '20:00', '20:00'))->toMatchArray(['status' => 'rejected', 'reason' => 'schedule_invalid'])
        ->and($push('2027-01-09', '20:00', '07:00'))->toMatchArray(['status' => 'rejected', 'reason' => 'schedule_invalid']);
});

test('after 01:00 the turn\'s messages go while the evening\'s session still runs, and wait once it has ended', function (string $ends, bool $sent) {
    // 01:30 on Friday: Thursday's queue, one in the room for 5 minutes, two booked at home.
    $clinic = cdEvening('2026-12-31T23:30:00Z', [['in_room', '2026-12-30T10:00:00Z', null], ['booked', '2026-12-30T10:05:00Z', null],
        ['booked', '2026-12-30T10:10:00Z', null]]);
    $this->fx()->table('schedules')->where('practitioner_id', $clinic['doctor'])->update(['end_time' => $ends]);
    $this->fx()->table('visits')->where('id', $clinic['ids'][0])->update(['started_at' => '2026-12-31T23:25:00Z', 'arrived_at' => '2026-12-31T23:00:00Z']);

    app(MessageWorker::class)->runOnce();
    app(MessageWorker::class)->runOnce();

    expect(collect(FakeMessageProvider::$sent)->where('kind', 'turn_near')->isNotEmpty())->toBe($sent);
})->with(['the session runs until 03:00' => ['03:00', true], 'the session ended at 01:00' => ['01:00', false]]);

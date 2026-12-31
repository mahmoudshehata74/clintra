<?php

use App\Support\Messages\FakeMessageProvider;
use App\Support\Messages\MessageWorker;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * The live turn's automatic messages (TURN.md, part 4): migration 000105,
 * MessageWorker's turn scan and claim with the fake provider. Times are
 * pinned: the rules are about Cairo hours and the session.
 */

/**
 * A queue day at 19:00 Cairo on 29 December 2026: two done (10 minutes each), one in the room for 4 minutes, then
 * `$waiting` more booked and confirmed by the front desk the day before (positions from 4); the turn's messages on; a device
 * synced a minute ago. Returns the waiting visits' ids.
 */
function tmClinic(int $waiting = 3, array $settings = []): array
{
    $test = test();
    config(['messages.enabled' => true, 'messages.provider' => 'fake', 'messages.link_base' => 'https://app.example.com']);
    FakeMessageProvider::$sent = [];
    FakeMessageProvider::$unsupported = [];
    $now = Carbon::parse('2026-12-29 19:00', 'Africa/Cairo');
    $test->travelTo($now);
    $credential = makeAuthenticatedDevice();
    $orgId = $credential['orgId'];
    $test->cleanupFirst(function () use ($orgId) {
        $fx = test()->fx();
        $fx->table('sync_ledger')->where('org_id', $orgId)->whereIn('entity', ['auto_messages', 'visit_links', 'messages'])->delete();
        $fx->table('audit_log')->where('org_id', $orgId)->where('entity', 'messages')->delete();
        $fx->table('messages')->where('org_id', $orgId)->delete();
        $fx->table('visit_links')->where('org_id', $orgId)->delete();
        $fx->table('auto_messages')->where('org_id', $orgId)->delete();
        $fx->table('clinic_message_settings')->where('org_id', $orgId)->delete();
        $fx->table('device_syncs')->where('org_id', $orgId)->delete();
    });
    $test->fx()->table('organizations')->where('id', $orgId)->update(['name' => 'عيادة النور']);
    $test->fx()->table('locations')->where('id', $credential['locationId'])->update(['phone' => '+20221234567']);
    $doctor = $test->makePractitioner($orgId, $test->makeSpecialtyTemplate(null), 'د. أحمد المصري');
    $test->fx()->table('clinic_message_settings')->insert(array_merge(['org_id' => $orgId, 'enabled' => true, 'turn' => true], $settings));
    $test->fx()->table('device_syncs')->insert(['device_id' => $credential['deviceId'], 'org_id' => $orgId,
        'location_id' => $credential['locationId'], 'synced_at' => $now->copy()->subMinute()->toIso8601String()]);
    $visit = function (int $position, string $status, ?int $startedAgo = null, ?int $lasted = null) use ($test, $credential, $orgId, $doctor, $now) {
        $patient = $test->makePatient($orgId, 'مريضة تجريبية '.$position);
        $test->fx()->table('patients')->where('id', $patient)->update(['phone' => '+2010055501'.str_pad((string) $position, 2, '0', STR_PAD_LEFT)]);
        $started = $startedAgo === null ? null : $now->copy()->subMinutes($startedAgo);

        return $test->makeVisit($orgId, $credential['locationId'], $doctor, $patient, $credential['membershipId'], [
            'visit_date' => '2026-12-29', 'position' => $position, 'status' => $status, 'scheduled_at' => null,
            'created_at' => $now->copy()->subDay()->toIso8601String(), 'started_at' => $started?->toIso8601String(),
            'ended_at' => $lasted === null ? null : $started->copy()->addMinutes($lasted)->toIso8601String(),
        ]);
    };
    $visit(1, 'completed', 40, 10);
    $visit(2, 'completed', 25, 10);
    $visit(3, 'in_room', 4);
    $ids = [];
    for ($i = 0; $i < $waiting; $i++) {
        $visitId = $visit(4 + $i, 'booked');
        $ids[] = $visitId;
        $patient = $test->fx()->table('visits')->where('id', $visitId)->value('patient_id');
        $confirmedAt = $now->copy()->subDay()->addMinutes(5)->toIso8601String();
        $test->fx()->table('messages')->insert(['id' => (string) Str::uuid(), 'org_id' => $orgId,
            'location_id' => $credential['locationId'], 'patient_id' => $patient, 'visit_id' => $visitId,
            'template_key' => 'booking_confirmation', 'channel' => 'whatsapp',
            'phone' => '+2010055501'.str_pad((string) (4 + $i), 2, '0', STR_PAD_LEFT), 'body' => 'تأكيد حجز تجريبي',
            'created_by' => $credential['membershipId'], 'attempted_at' => $confirmedAt, 'marked_sent_at' => $confirmedAt, 'created_at' => $confirmedAt]);
    }

    return compact('credential', 'orgId', 'doctor', 'ids', 'now', 'visit');
}

function tmRows(array $clinic): array
{
    return test()->fx()->table('auto_messages')->where('org_id', $clinic['orgId'])->orderBy('created_at')->orderBy('template_key')->get()
        ->map(fn ($row) => (array) $row)->all();
}

/** One worker run after `$minutes` (a fresh worker each time, as the loop's own 15-second scan allows). */
function tmRun(array $clinic, int $minutes = 0): bool
{
    test()->travelTo($clinic['now']->copy()->addMinutes($minutes));

    return app(MessageWorker::class)->runOnce();
}

/** A sync from another branch does not refresh this visit's branch. */
function tmSyncSiblingBranch(array $credential, Carbon $at): void
{
    $test = test();
    $orgId = $credential['orgId'];
    $locationId = $test->makeLocation($orgId, 'Another branch');
    $deviceId = $test->makeDevice($orgId, $locationId, $credential['membershipId']);
    $test->fx()->table('device_syncs')->insert(['device_id' => $deviceId, 'org_id' => $orgId,
        'location_id' => $locationId, 'synced_at' => $at->toIso8601String()]);
}

test('off for every clinic until the panel turns it on', function () {
    $clinic = tmClinic(settings: ['turn' => false]);
    $ran = tmRun($clinic);
    expect(tmRows($clinic))->toBe([]);
    expect($ran)->toBeFalse();
});

test('"دورك قرّب" goes once to those near and not arrived, with the clinic, the doctor, how many ahead, about when, the link and the phone; never a name', function () {
    $clinic = tmClinic(5);
    expect(tmRun($clinic))->toBeTrue();
    expect(tmRun($clinic))->toBeTrue();
    expect(tmRun($clinic))->toBeTrue();
    expect(tmRun($clinic))->toBeTrue();
    expect(tmRun($clinic))->toBeFalse();

    // Positions 4 to 7 are 1 to 4 ahead (the room counts); 8 is 5 ahead, farther than the default of 4 with no setting saved.
    $rows = collect(tmRows($clinic))->where('template_key', 'turn_near');
    expect($rows->pluck('visit_id')->sort()->values()->all())->toBe(collect(array_slice($clinic['ids'], 0, 4))->sort()->values()->all())
        ->and($rows->pluck('status')->unique()->all())->toBe(['sent']);
    $first = collect(FakeMessageProvider::$sent)->firstWhere('to', '+201005550104');
    expect($first['kind'])->toBe('turn_near')
        // 6 of the room's 10 minutes left: 19:06, one time rounded to 19:10.
        ->and(array_slice($first['parameters'], 0, 4))->toBe(['عيادة النور', 'د. أحمد المصري', '1', 'حوالي 7:10 م'])
        ->and($first['parameters'][4])->toMatch('~^https://app\.example\.com/r/[A-Za-z0-9_-]{22}$~')
        ->and($first['parameters'][5])->toBe('02 2123 4567')
        ->and(implode(' ', $first['parameters']))->not->toContain('مريضة');
});

test('read again before it goes: arrived a second ago, stale data, opted out, or messaged by the front desk in the last 30 minutes', function (Closure $change, string $reason) {
    $clinic = tmClinic(1);
    app(MessageWorker::class)->runOnce();
    // The claim of that first run already sent it; queue a fresh one to test the claim's checks.
    $this->fx()->table('auto_messages')->where('org_id', $clinic['orgId'])->delete();
    $this->fx()->table('sync_ledger')->where('org_id', $clinic['orgId'])->whereIn('entity', ['auto_messages', 'visit_links'])->delete();
    $this->fx()->table('visit_links')->where('org_id', $clinic['orgId'])->delete();
    FakeMessageProvider::$sent = [];
    expect((bool) Illuminate\Support\Facades\DB::connection('pgsql_worker')->selectOne('SELECT turn_enqueue(?::timestamptz, ?::uuid, ?) AS ok',
        [$clinic['now']->toIso8601String(), $clinic['ids'][0], 'turn_near'])->ok)->toBeTrue();
    $change($clinic);
    tmRun($clinic, 1);

    expect([tmRows($clinic)[0]['status'], tmRows($clinic)[0]['reason']])->toBe(['skipped', $reason]);
    expect(FakeMessageProvider::$sent)->toBe([]);
})->with([
    'arrived a second ago' => [fn (array $c) => test()->fx()->table('visits')->where('id', $c['ids'][0])->update(['status' => 'arrived']), 'arrived'],
    'the clinic offline for 4 minutes' => [fn (array $c) => test()->fx()->table('device_syncs')->where('org_id', $c['orgId'])
        ->update(['synced_at' => $c['now']->copy()->subMinutes(3)->toIso8601String()]), 'stale'],
    'opted out' => [fn (array $c) => test()->fx()->table('patients')->where('id', test()->fx()->table('visits')->where('id', $c['ids'][0])->value('patient_id'))
        ->update(['messages_opt_out' => true]), 'opted_out'],
    'the front desk sent it' => [function (array $c) {
        $visit = test()->fx()->table('visits')->where('id', $c['ids'][0])->first();
        test()->fx()->table('messages')->insert(['id' => (string) Str::uuid(), 'org_id' => $c['orgId'], 'location_id' => $visit->location_id,
            'patient_id' => $visit->patient_id, 'visit_id' => $visit->id, 'template_key' => 'turn_near', 'channel' => 'whatsapp',
            'phone' => '+201005550104', 'body' => 'دورك قرّب', 'created_by' => $c['credential']['membershipId'],
            'attempted_at' => $c['now']->copy()->subMinutes(10)->toIso8601String(), 'created_at' => $c['now']->copy()->subMinutes(10)->toIso8601String()]);
    }, 'sent_by_clinic'],
    'no longer near: two walk-ins placed before' => [function (array $c) {
        ($c['visit'])(0, 'arrived');
        test()->fx()->table('visits')->where('id', $c['ids'][0])->update(['position' => 9]);
        ($c['visit'])(8, 'arrived');
        ($c['visit'])(7, 'arrived');
        ($c['visit'])(6, 'arrived');
    }, 'not_near'],
]);

test('a queue that has not moved for 40 minutes queues no "دورك قرّب", and one queued before is skipped', function () {
    // The room's visit started at 18:56 and today's median is 10: by 19:40 nothing has moved for 44 minutes.
    $clinic = tmClinic(1);
    $clinic['now'] = $clinic['now']->copy()->addMinutes(40);
    $this->fx()->table('device_syncs')->where('org_id', $clinic['orgId'])->update(['synced_at' => $clinic['now']->copy()->subMinute()->toIso8601String()]);
    tmRun($clinic);
    expect(collect(tmRows($clinic))->where('template_key', 'turn_near')->all())->toBe([]);

    Illuminate\Support\Facades\DB::connection('pgsql_worker')->selectOne('SELECT turn_enqueue(?::timestamptz, ?::uuid, ?) AS ok',
        [$clinic['now']->toIso8601String(), $clinic['ids'][0], 'turn_near']);
    tmRun($clinic);
    expect(collect(tmRows($clinic))->firstWhere('template_key', 'turn_near'))->toMatchArray(['status' => 'skipped', 'reason' => 'no_movement']);
    expect(FakeMessageProvider::$sent)->toBe([]);

    // The queue moves again (the room's patient is done): it is queued again and goes.
    $this->fx()->table('visits')->where('org_id', $clinic['orgId'])->where('status', 'in_room')
        ->update(['status' => 'completed', 'ended_at' => $clinic['now']->toIso8601String()]);
    tmRun($clinic);
    tmRun($clinic);
    expect(collect(tmRows($clinic))->where('template_key', 'turn_near')->pluck('status')->all())->toBe(['sent']);
    expect(collect(FakeMessageProvider::$sent)->pluck('kind')->all())->toContain('turn_near');
});

test('near and delay messages skipped as stale can go once after a fresh sync', function () {
    $clinic = tmClinic(1);
    $this->makeDayState($clinic['doctor'], $clinic['credential']['locationId'], '2026-12-29', ['delay_minutes' => 40]);
    foreach (['turn_near', 'doctor_late'] as $kind) {
        expect((bool) Illuminate\Support\Facades\DB::connection('pgsql_worker')->selectOne(
            'SELECT turn_enqueue(?::timestamptz, ?::uuid, ?) AS ok', [$clinic['now']->toIso8601String(), $clinic['ids'][0], $kind])->ok)->toBeTrue();
    }

    expect(tmRun($clinic, 3))->toBeFalse();
    $stale = collect(tmRows($clinic))->keyBy('template_key');
    expect($stale['turn_near'])->toMatchArray(['status' => 'skipped', 'reason' => 'stale']);
    expect($stale['doctor_late'])->toMatchArray(['status' => 'skipped', 'reason' => 'stale']);
    tmSyncSiblingBranch($clinic['credential'], $clinic['now']->copy()->addMinutes(4));
    expect(tmRun($clinic, 4))->toBeFalse();
    expect(collect(tmRows($clinic))->keyBy('template_key')->all())->toBe($stale->all());
    expect(FakeMessageProvider::$sent)->toBe([]);

    $this->fx()->table('device_syncs')->where('org_id', $clinic['orgId'])
        ->update(['synced_at' => $clinic['now']->copy()->addMinutes(5)->toIso8601String()]);
    tmRun($clinic, 5);
    tmRun($clinic, 6);
    expect(tmRun($clinic, 7))->toBeFalse();

    $sent = collect(tmRows($clinic))->keyBy('template_key');
    expect($sent)->toHaveCount(2);
    expect($sent['turn_near'])->toMatchArray(['id' => $stale['turn_near']['id'], 'status' => 'sent', 'reason' => null]);
    expect($sent['doctor_late'])->toMatchArray(['id' => $stale['doctor_late']['id'], 'status' => 'sent', 'reason' => null]);
    expect(array_column(FakeMessageProvider::$sent, 'kind'))->toBe(['turn_near', 'doctor_late']);
});

test('"فيه تأخير" from a 15-minute delay, skipped when the delay is taken back before it goes', function () {
    $clinic = tmClinic(1);
    $this->makeDayState($clinic['doctor'], $clinic['credential']['locationId'], '2026-12-29', ['delay_minutes' => 40]);
    FakeMessageProvider::$unsupported = ['turn_near'];
    tmRun($clinic);
    tmRun($clinic);
    $rows = collect(tmRows($clinic));
    expect($rows->firstWhere('template_key', 'turn_near'))->toMatchArray(['status' => 'skipped', 'reason' => 'no_template'])
        ->and($rows->firstWhere('template_key', 'doctor_late'))->toMatchArray(['status' => 'sent']);
    $late = collect(FakeMessageProvider::$sent)->firstWhere('kind', 'doctor_late');
    expect(array_slice($late['parameters'], 0, 3))->toBe(['عيادة النور', 'د. أحمد المصري', '40']);

    $other = tmClinic(1);
    $this->makeDayState($other['doctor'], $other['credential']['locationId'], '2026-12-29', ['delay_minutes' => 40]);
    FakeMessageProvider::$unsupported = ['turn_near'];
    $this->travelTo($other['now']);
    Illuminate\Support\Facades\DB::connection('pgsql_worker')->selectOne('SELECT turn_enqueue(?::timestamptz, ?::uuid, ?) AS ok',
        [$other['now']->toIso8601String(), $other['ids'][0], 'doctor_late']);
    $this->fx()->table('day_state')->where('practitioner_id', $other['doctor'])->update(['delay_minutes' => 0]);
    // The scan sees no delay any more; "دورك قرّب" goes first (skipped, no template), then the late one is read again.
    tmRun($other);
    tmRun($other);
    expect(collect(tmRows($other))->firstWhere('template_key', 'doctor_late'))->toMatchArray(['status' => 'skipped', 'reason' => 'not_late']);
});

test('they follow the session: never between 01:00 and 08:00, from 2 hours before the start, and "دورك قرّب" before anything else', function () {
    $clinic = tmClinic(1, ['confirmation' => true]);
    // A confirmation queued earlier for another visit, still waiting: the turn's message goes first.
    $later = ($clinic['visit'])(20, 'booked');
    $this->fx()->table('visits')->where('id', $later)->update(['visit_date' => '2026-12-31', 'scheduled_at' => Carbon::parse('2026-12-31 18:00', 'Africa/Cairo')->toIso8601String(),
        'created_at' => $clinic['now']->copy()->subMinutes(5)->toIso8601String()]);
    tmRun($clinic);
    expect(FakeMessageProvider::$sent[0]['kind'])->toBe('turn_near');

    $night = tmClinic(1);
    $night['now'] = Carbon::parse('2026-12-30 02:00', 'Africa/Cairo');
    $this->fx()->table('device_syncs')->where('org_id', $night['orgId'])->update(['synced_at' => $night['now']->copy()->subMinute()->toIso8601String()]);
    Illuminate\Support\Facades\DB::connection('pgsql_worker')->selectOne('SELECT turn_enqueue(?::timestamptz, ?::uuid, ?) AS ok',
        [Carbon::parse('2026-12-29 23:00', 'Africa/Cairo')->toIso8601String(), $night['ids'][0], 'turn_near']);
    expect(tmRun($night))->toBeFalse();
    expect(collect(tmRows($night))->firstWhere('template_key', 'turn_near')['status'])->toBe('queued');

    $early = tmClinic(1);
    $this->fx()->table('schedules')->insert(['id' => (string) Str::uuid(), 'practitioner_id' => $early['doctor'], 'location_id' => $early['credential']['locationId'],
        'weekday' => 2, 'start_time' => '22:00', 'end_time' => '23:59', 'mode' => 'queue']);
    $this->cleanupFirst(fn () => test()->fx()->table('schedules')->where('practitioner_id', $early['doctor'])->delete());
    Illuminate\Support\Facades\DB::connection('pgsql_worker')->selectOne('SELECT turn_enqueue(?::timestamptz, ?::uuid, ?) AS ok',
        [$early['now']->toIso8601String(), $early['ids'][0], 'turn_near']);
    // 19:00 is 3 hours before a 22:00 start: left queued.
    tmRun($early);
    expect(collect(tmRows($early))->firstWhere('template_key', 'turn_near')['status'])->toBe('queued');
});

test('a same-day queue booking gets its turn link 2 minutes after it is made, with its number, not a confirmation', function () {
    $clinic = tmClinic(0, ['confirmation' => true]);
    $walkIn = ($clinic['visit'])(4, 'booked');
    $this->fx()->table('visits')->where('id', $walkIn)->update(['created_at' => $clinic['now']->copy()->subMinute()->toIso8601String()]);
    // Next in the queue, so near too: that message is the other kind's, left without a template here.
    FakeMessageProvider::$unsupported = ['turn_near'];
    tmRun($clinic);
    expect(collect(tmRows($clinic))->pluck('template_key')->all())->not->toContain('turn_link');
    tmRun($clinic, 2);
    tmRun($clinic, 2);

    expect(collect(tmRows($clinic))->pluck('template_key')->all())->not->toContain('booking_confirmation');
    expect(collect(tmRows($clinic))->firstWhere('template_key', 'turn_link'))->toMatchArray(['status' => 'sent']);
    [$sent] = FakeMessageProvider::$sent;
    expect($sent['kind'])->toBe('turn_link')
        ->and(array_slice($sent['parameters'], 0, 4))->toBe(['عيادة النور', 'د. أحمد المصري', 'نمرتك 4', '02 2123 4567']);
});

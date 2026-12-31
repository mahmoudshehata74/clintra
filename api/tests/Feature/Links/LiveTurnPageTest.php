<?php

use App\Support\ClinicDay;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The live turn on the patient's page (TURN.md, part 2; screen 33): migration
 * 000103's link_page() facts, TurnCalculator and LinkPageController. Times are
 * the real clock's: link_page() reads the database's now().
 */

/**
 * A clinic whose doctor works today at one branch, with a schedule from an hour ago, the turn on (near at 3) and a
 * device synced a minute ago. Every patient is invented; none of their names may reach the page.
 */
function ltClinic(): array
{
    $test = test();
    $credential = makeAuthenticatedDevice();
    $orgId = $credential['orgId'];
    $locationId = $credential['locationId'];
    $test->cleanupFirst(function () use ($orgId) {
        $fx = test()->fx();
        $fx->table('sync_ledger')->where('org_id', $orgId)->whereIn('entity', ['visit_links', 'visit_responses', 'turn_settings'])->delete();
        $fx->table('audit_log')->where('org_id', $orgId)->whereIn('entity', ['visit_links', 'turn_settings'])->delete();
        $fx->table('visit_responses')->where('org_id', $orgId)->delete();
        $fx->table('visit_links')->where('org_id', $orgId)->delete();
        $fx->table('turn_settings')->where('org_id', $orgId)->delete();
        $fx->table('device_syncs')->where('org_id', $orgId)->delete();
        $fx->table('schedules')->whereIn('practitioner_id', $fx->table('practitioners')->where('org_id', $orgId)->pluck('id'))->delete();
    });
    $test->fx()->table('organizations')->where('id', $orgId)->update(['name' => 'عيادة النور التجريبية']);
    $test->fx()->table('locations')->where('id', $locationId)->update(['name' => 'فرع التجربة', 'phone' => '+20221234567']);
    $doctor = $test->makePractitioner($orgId, $test->makeSpecialtyTemplate(null), 'د. منير التجريبي');
    // The clinic's day, not the calendar's: past midnight the evening's queue is still today's.
    $today = ClinicDay::today();
    $test->fx()->table('turn_settings')->insert(['id' => (string) Str::uuid(), 'org_id' => $orgId, 'location_id' => $locationId,
        'enabled' => true, 'near_at' => 3, 'updated_by' => $credential['membershipId'], 'updated_at' => now()->toIso8601String()]);
    ltSynced($credential, now()->subMinute());

    return compact('credential', 'orgId', 'locationId', 'doctor', 'today');
}

/**
 * A session start still to come on today's clinic day: an hour from now, or at most 05:58 the next morning (the clinic
 * day ends at 06:00), with an end of 06:00 that holds for any start.
 */
function ltLaterStart(): string
{
    $minute = min(ClinicDay::minutes(now('Africa/Cairo')->format('H:i')) + 60, 24 * 60 - 2) + 6 * 60;

    return sprintf('%02d:%02d', intdiv($minute, 60) % 24, $minute % 60);
}

function ltSynced(array $credential, Carbon $at): void
{
    test()->fx()->table('device_syncs')->upsert([['device_id' => $credential['deviceId'], 'org_id' => $credential['orgId'],
        'location_id' => $credential['locationId'], 'synced_at' => $at->toIso8601String()]], ['device_id'], ['synced_at']);
}

/**
 * The day's queue: one visit per entry [status, minutes since it started, minutes it lasted, minutes since it arrived],
 * positions in order (arrived 2 hours ago unless said). Returns the visit ids.
 */
function ltQueue(array $clinic, array $rows, array $extra = []): array
{
    $test = test();
    $ids = [];
    foreach ($rows as $i => $row) {
        [$status, $startedAgo, $lasted] = $row;
        $arrivedAgo = $row[3] ?? 120;
        $patient = $test->makePatient($clinic['orgId'], 'مريضة تجريبية رقم '.($i + 1));
        $started = $startedAgo === null ? null : now()->subMinutes($startedAgo);
        $ids[] = $test->makeVisit($clinic['orgId'], $extra['location'] ?? $clinic['locationId'], $extra['doctor'] ?? $clinic['doctor'], $patient,
            $clinic['credential']['membershipId'], [
                'visit_date' => $extra['date'] ?? $clinic['today'], 'position' => ($extra['from'] ?? 1) + $i, 'status' => $status, 'scheduled_at' => null,
                'created_at' => now()->subHours(3)->toIso8601String(),
                'started_at' => $started?->toIso8601String(), 'ended_at' => $lasted === null ? null : $started->copy()->addMinutes($lasted)->toIso8601String(),
                'arrived_at' => in_array($status, ['arrived', 'in_room', 'completed'], true) ? now()->subMinutes($arrivedAgo)->toIso8601String() : null,
            ]);
    }

    return $ids;
}

/** A link of the visit, written as the device would have made it while it was booked. */
function ltLink(array $clinic, string $visitId): string
{
    $token = rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=');
    test()->fx()->table('visit_links')->insert(['id' => (string) Str::uuid(), 'org_id' => $clinic['orgId'], 'visit_id' => $visitId,
        'token_hash' => hash('sha256', $token),
        'expires_at' => Carbon::parse(test()->fx()->table('visits')->where('id', $visitId)->value('visit_date'), 'Africa/Cairo')->addDay()->setTime(6, 0)->toIso8601String(),
        'created_by' => $clinic['credential']['membershipId'], 'created_at' => now()->subHours(2)->toIso8601String()]);

    return $token;
}

/** Two done (10 minutes each), one in the room for 4, then the rest. */
function ltBusyDay(): array
{
    return [['completed', 60, 10], ['completed', 40, 10], ['in_room', 4, null], ['arrived', null, null], ['booked', null, null],
        ['booked', null, null], ['booked', null, null], ['booked', null, null]];
}

function ltPage(string $token): string
{
    $html = test()->get("/r/{$token}")->assertOk()->getContent();
    expect($html)->not->toContain('مريضة تجريبية')->not->toContain('د. منير التجريبي')->not->toContain('<script');

    return $html;
}

test('waiting: how many are ahead, about when, the buttons, how fresh, and a refresh every minute; no name', function () {
    $clinic = ltClinic();
    $ids = ltQueue($clinic, ltBusyDay());
    $html = ltPage(ltLink($clinic, $ids[7]));

    expect($html)->toContain('<span>قدامك</span><b class="num">5</b>')->toMatch('/دورك (بين \d{1,2}:\d{2}( [صم])? و|حوالي) \d{1,2}:\d{2} [صم]/u')
        ->toContain('الأرقام تقريبية وبتتغيّر مع كل كشف.')->toContain('أنا في الطريق')->toContain('عايز أأجّل')
        ->toContain('اتحدّثت دلوقتي')->toContain('>حدّث</a>')->toContain('content="60;url=/r/');
});

test('near, next and the room: the design\'s words and a refresh every 30 seconds', function () {
    $clinic = ltClinic();
    $ids = ltQueue($clinic, ltBusyDay());

    expect(ltPage(ltLink($clinic, $ids[5])))->toContain('class="ahead near"')->toContain('دورك قرّب، اتحرك دلوقتي.')
        ->toContain('content="30;url=');
    expect(ltPage(ltLink($clinic, $ids[3])))->toContain('إنت اللي بعده')->toContain('خليك جنب باب الكشف.')->toContain('مش هلحق');
    expect(ltPage(ltLink($clinic, $ids[2])))->toContain('دورك دلوقتي')->toContain('اتفضل ادخل للدكتور.')->not->toContain('عايز أأجّل');
    expect(ltPage(ltLink($clinic, $ids[0])))->toContain('زيارتك خلصت')->toContain('ألف سلامة عليك.')->not->toContain('http-equiv="refresh"');
});

test('the branch\'s setting says when the page turns near; with none saved it is at 4 ahead', function () {
    $clinic = ltClinic();
    $token = ltLink($clinic, ltQueue($clinic, ltBusyDay())[6]);

    expect(ltPage($token))->toContain('<b class="num">4</b>')->not->toContain('class="ahead near"');
    test()->fx()->table('turn_settings')->where('org_id', $clinic['orgId'])->delete();
    expect(ltPage($token))->toContain('class="ahead near"')->toContain('<b class="num">4</b>')->toContain('دورك قرّب، اتحرك دلوقتي.');
});

test('next, not arrived: call the clinic, with its phone', function () {
    $clinic = ltClinic();
    $ids = ltQueue($clinic, [['completed', 60, 10], ['completed', 40, 10], ['in_room', 4, null], ['booked', null, null]]);

    expect(ltPage(ltLink($clinic, $ids[3])))->toContain('إنت اللي بعده')->toContain('لو لسه ماوصلتش، كلّم العيادة: ')
        ->toContain('02 2123 4567')->toContain('مش هلحق');
});

test('passed: someone after them was called while they had not arrived', function () {
    $clinic = ltClinic();
    $ids = ltQueue($clinic, [['completed', 60, 10], ['booked', null, null], ['in_room', 4, null]]);

    expect(ltPage(ltLink($clinic, $ids[1])))->toContain('دورك عدّى')->toContain('تعالى دلوقتي وبلّغ الاستقبال أول ما توصل، أو اتصل: ')
        ->toContain('02 2123 4567');
});

test('someone who never came is not ahead: 2, 4 and 6 passed, 8 in the room, 9 here, 10 has 2 ahead', function () {
    $clinic = ltClinic();
    $ids = ltQueue($clinic, [['completed', 120, 10], ['booked', null, null], ['completed', 100, 10], ['booked', null, null],
        ['completed', 80, 10], ['booked', null, null], ['completed', 30, 10], ['in_room', 5, null, 40], ['arrived', null, null, 25],
        ['booked', null, null]]);

    expect(ltPage(ltLink($clinic, $ids[9])))->toContain('<span>قدامك</span><b class="num">2</b>')->toContain('دورك قرّب، اتحرك دلوقتي.');
    expect(ltPage(ltLink($clinic, $ids[3])))->toContain('دورك عدّى');
});

test('an urgent case taken early while 3 sits in the clinic: nobody at home is told their turn passed', function () {
    $clinic = ltClinic();
    $ids = ltQueue($clinic, [['completed', 60, 10], ['completed', 40, 10], ['arrived', null, null, 35], ['booked', null, null],
        ['booked', null, null], ['booked', null, null], ['booked', null, null], ['in_room', 5, null, 20]]);

    foreach ([3, 4, 5, 6] as $home) {
        expect(ltPage(ltLink($clinic, $ids[$home])))->not->toContain('دورك عدّى');
    }
    expect(ltPage(ltLink($clinic, $ids[4])))->toContain('<span>قدامك</span><b class="num">3</b>');
});

test('a patient whose turn passed and who then arrives is ahead again', function () {
    $clinic = ltClinic();
    $ids = ltQueue($clinic, [['completed', 30, 10], ['arrived', null, null, 2], ['in_room', 20, null, 25], ['booked', null, null]]);

    expect(ltPage(ltLink($clinic, $ids[1])))->toContain('إنت اللي بعده');
    expect(ltPage(ltLink($clinic, $ids[3])))->toContain('<span>قدامك</span><b class="num">2</b>');
});

test('before the doctor starts: the start, the number, and a refresh every 5 minutes', function () {
    $clinic = ltClinic();
    $ids = ltQueue($clinic, [['booked', null, null], ['booked', null, null], ['booked', null, null]]);
    $this->fx()->table('schedules')->insert(['id' => (string) Str::uuid(), 'practitioner_id' => $clinic['doctor'], 'location_id' => $clinic['locationId'],
        'weekday' => Carbon::parse($clinic['today'])->dayOfWeek, 'start_time' => ltLaterStart(), 'end_time' => '06:00', 'mode' => 'queue', 'slot_minutes' => 15]);

    expect(ltPage(ltLink($clinic, $ids[2])))->toContain('<b class="num">2</b>')->toContain('الدكتور بيبدأ حوالي')
        ->toContain('نمرتك 3. متنزلش دلوقتي.')->toContain('content="300;url=')->not->toContain('أنا في الطريق');
});

test('before the start with every device of the clinic off: the number and the start, no count and no freshness line', function () {
    $clinic = ltClinic();
    $ids = ltQueue($clinic, [['booked', null, null], ['booked', null, null], ['booked', null, null]]);
    $this->fx()->table('schedules')->insert(['id' => (string) Str::uuid(), 'practitioner_id' => $clinic['doctor'], 'location_id' => $clinic['locationId'],
        'weekday' => Carbon::parse($clinic['today'])->dayOfWeek, 'start_time' => ltLaterStart(), 'end_time' => '06:00', 'mode' => 'queue', 'slot_minutes' => 15]);
    ltSynced($clinic['credential'], now()->subHours(9));

    expect(ltPage(ltLink($clinic, $ids[2])))->toContain('نمرتك 3')->toContain('الدكتور بيبدأ حوالي')->toContain('عايز أأجّل')
        ->not->toContain('قدامك')->not->toContain('مفيش تحديث')->not->toContain('آخر تحديث')->not->toContain('اتحدّثت');
});

test('every device off and no known start: the page of the days before', function () {
    $clinic = ltClinic();
    $ids = ltQueue($clinic, [['booked', null, null], ['booked', null, null]]);
    ltSynced($clinic['credential'], now()->subHours(9));

    expect(ltPage(ltLink($clinic, $ids[1])))->toContain('هاجي')->toContain('عايز أأجّل')
        ->not->toContain('قدامك')->not->toContain('مفيش تحديث');
});

test('a queue that has not moved for 40 minutes: the count without a time, and when it last moved, with the phone', function () {
    $clinic = ltClinic();
    $ids = ltQueue($clinic, [['completed', 80, 10], ['completed', 60, 10], ['in_room', 40, null, 50], ['arrived', null, null, 50],
        ['booked', null, null], ['booked', null, null], ['booked', null, null]]);

    expect(ltPage(ltLink($clinic, $ids[6])))->toContain('<span>قدامك</span><b class="num">4</b>')
        ->toMatch('/آخر حركة في الدور من 4[01] دقيقة. لو قلقان اتصل: /u')->toContain('02 2123 4567')
        ->not->toContain('دورك ')->not->toContain('اتحدّثت دلوقتي')
        // The phone at the end of a wrapping line stays in one piece.
        ->toContain('bdi{white-space:nowrap}');
});

test('a late doctor is said, with the delay', function () {
    $clinic = ltClinic();
    $ids = ltQueue($clinic, ltBusyDay());
    $this->makeDayState($clinic['doctor'], $clinic['locationId'], $clinic['today'], ['delay_minutes' => 40]);

    expect(ltPage(ltLink($clinic, $ids[7])))->toContain('فيه تأخير حوالي 40 دقيقة. متستعجلش.')->not->toContain('متأخر');
});

test('the clinic offline for 3, 7 and 15 minutes: the time, then the count alone, then the phone', function () {
    $clinic = ltClinic();
    $ids = ltQueue($clinic, ltBusyDay());
    $token = ltLink($clinic, $ids[7]);

    ltSynced($clinic['credential'], now()->subMinutes(3));
    expect(ltPage($token))->toContain('آخر تحديث من 3 دقايق')->toContain('دورك ');
    ltSynced($clinic['credential'], now()->subMinutes(7));
    expect(ltPage($token))->toContain('آخر تحديث من 7 دقايق')->toContain('<b class="num">5</b>')->not->toContain('دورك ');
    ltSynced($clinic['credential'], now()->subMinutes(15));
    expect(ltPage($token))->toContain('مفيش تحديث من العيادة')->toContain('اتصل اطمّن على دورك: ')->toContain('02 2123 4567')
        ->toContain('آخر تحديث من 15 دقيقة')->not->toContain('قدامك');
    ltSynced($clinic['credential'], now()->subMinutes(61));
    expect(ltPage($token))->not->toContain('http-equiv="refresh"');
});

test('"أنا في الطريق" is a response of its own, once; "مش هلحق" is a postpone; a response never moves the visit', function () {
    $clinic = ltClinic();
    $ids = ltQueue($clinic, ltBusyDay());
    $token = ltLink($clinic, $ids[6]);

    expect($this->post("/r/{$token}", ['response' => 'on_way'])->assertOk()->getContent())->toContain('قلتلنا إنك في الطريق.')
        ->not->toContain('value="on_way"');
    $this->post("/r/{$token}", ['response' => 'on_way'])->assertOk();
    expect($this->fx()->table('visit_responses')->where('visit_id', $ids[6])->pluck('response')->all())->toBe(['on_way']);
    expect($this->post("/r/{$token}", ['response' => 'postpone'])->assertOk()->getContent())->toContain('وصلنا طلبك');
    expect($this->fx()->table('visits')->where('id', $ids[6])->first(['status', 'position', 'visit_date']))
        ->toMatchObject(['status' => 'booked', 'position' => 7, 'visit_date' => $clinic['today']]);
    $rows = collect($this->withToken($clinic['credential']['token'])->getJson('/api/sync/pull')->assertOk()->json('rows'))
        ->where('entity', 'visit_responses')->pluck('payload.response')->all();
    expect($rows)->toBe(['on_way', 'postpone']);
});

test('with the branch\'s turn off the link behaves as before: gone once the patient arrived', function () {
    $clinic = ltClinic();
    $this->fx()->table('turn_settings')->where('org_id', $clinic['orgId'])->update(['enabled' => false]);
    $ids = ltQueue($clinic, ltBusyDay());

    expect(ltPage(ltLink($clinic, $ids[3])))->toContain('اللينك ده خلص');
    expect(ltPage(ltLink($clinic, $ids[7])))->toContain('ميعادك')->not->toContain('قدامك');
});

test('before the visit\'s day the page is the confirmation page', function () {
    $clinic = ltClinic();
    $ids = ltQueue($clinic, [['booked', null, null]], ['date' => now('Africa/Cairo')->addDay()->toDateString()]);

    expect(ltPage(ltLink($clinic, $ids[0])))->toContain('ميعادك')->toContain('هاجي')->not->toContain('قدامك');
});

test('another doctor of the branch, the same doctor at another branch, and another clinic are never counted', function () {
    $clinic = ltClinic();
    $other = $this->makePractitioner($clinic['orgId'], $this->makeSpecialtyTemplate(null), 'د. تانية');
    $branch = $this->makeLocation($clinic['orgId'], 'فرع تاني');
    ltQueue($clinic, [['in_room', 3, null], ['arrived', null, null]], ['doctor' => $other]);
    // A doctor's positions are one list across branches: the other branch's visits are 21 and 22.
    ltQueue($clinic, [['in_room', 3, null], ['arrived', null, null]], ['location' => $branch, 'from' => 21]);
    $foreign = ltClinic();
    ltQueue($foreign, [['in_room', 3, null], ['arrived', null, null], ['arrived', null, null]]);
    $ids = ltQueue($clinic, [['completed', 30, 10], ['completed', 20, 10], ['booked', null, null], ['booked', null, null]]);

    // Only the one booked before them: the others' rooms and arrivals (positions 1 and 2 elsewhere) would make it 3.
    expect(ltPage(ltLink($clinic, $ids[3])))->toContain('<span>قدامك</span><b class="num">1</b>');
});

test('past midnight the link lives until 06:00 of the morning after the visit', function () {
    $clinic = ltClinic();
    $yesterday = now('Africa/Cairo')->subDay()->toDateString();
    $ids = ltQueue($clinic, [['completed', 60, 10], ['arrived', null, null]], ['date' => $yesterday]);
    $html = ltPage(ltLink($clinic, $ids[1]));

    if (now('Africa/Cairo')->hour < 6) {
        expect($html)->toContain('إنت اللي بعده');
    } else {
        expect($html)->toContain('اللينك ده خلص');
    }
});

test('a pull records the device\'s sync at most once a minute; a support session is not the clinic', function () {
    $clinic = ltClinic();
    $this->fx()->table('device_syncs')->where('device_id', $clinic['credential']['deviceId'])->delete();

    $this->withToken($clinic['credential']['token'])->getJson('/api/sync/pull')->assertOk();
    $first = $this->fx()->table('device_syncs')->where('device_id', $clinic['credential']['deviceId'])->value('synced_at');
    expect($first)->not->toBeNull();
    $this->withToken($clinic['credential']['token'])->getJson('/api/sync/pull')->assertOk();
    expect($this->fx()->table('device_syncs')->where('device_id', $clinic['credential']['deviceId'])->value('synced_at'))->toBe($first);

    $this->fx()->table('device_syncs')->where('device_id', $clinic['credential']['deviceId'])->update(['synced_at' => now()->subMinutes(2)->toIso8601String()]);
    $this->withToken($clinic['credential']['token'])->getJson('/api/sync/pull')->assertOk();
    expect(Carbon::parse($this->fx()->table('device_syncs')->where('device_id', $clinic['credential']['deviceId'])->value('synced_at'))
        ->gt(now()->subMinute()))->toBeTrue();
});

test('the page holds one read: link_page() runs no write', function () {
    $clinic = ltClinic();
    $ids = ltQueue($clinic, ltBusyDay());
    $token = ltLink($clinic, $ids[7]);
    DB::enableQueryLog();
    ltPage($token);
    $queries = collect(DB::getQueryLog())->pluck('query')->all();
    DB::disableQueryLog();

    expect($queries)->toHaveCount(1)->and($queries[0])->toStartWith('SELECT link_page(');
});

/** A live support session's token on the clinic (as VisitReviewsTest makes one). */
function ltSupportToken(array $clinic): string
{
    $test = test();
    $credential = $clinic['credential'];
    $code = $test->makeActivationCode($clinic['orgId'], $credential['locationId'], 'CLT-'.Str::random(20),
        ['purpose' => 'support', 'support_hours' => 1, 'include_clinical' => true, 'created_by_membership_id' => $credential['membershipId']]);
    $id = (string) Str::uuid();
    $test->fx()->table('device')->insert(['id' => $id, 'org_id' => $clinic['orgId'], 'location_id' => $credential['locationId'],
        'membership_id' => $credential['membershipId'], 'registered_at' => now()->toIso8601String(), 'series' => null,
        'kind' => 'support', 'expires_at' => now()->addHour()->toIso8601String(), 'include_clinical' => true,
        'support_admin_name' => 'Test admin', 'support_code_id' => $code]);
    $test->cleanupFirst(function () use ($id) {
        test()->fx()->table('device_syncs')->where('device_id', $id)->delete();
        test()->fx()->table('personal_access_tokens')->where('tokenable_id', $id)->delete();
        test()->fx()->table('device')->where('id', $id)->delete();
    });

    return (new App\Models\Device(['id' => $id]))->createToken('support', ['membership:'.$credential['membershipId'], 'support:read-only'],
        now()->addHour())->plainTextToken;
}

test('a support session\'s pull is not the clinic syncing', function () {
    $clinic = ltClinic();
    $this->fx()->table('device_syncs')->where('org_id', $clinic['orgId'])->delete();
    $this->withToken(ltSupportToken($clinic))->getJson('/api/sync/pull')->assertOk();
    expect($this->fx()->table('device_syncs')->where('org_id', $clinic['orgId'])->count())->toBe(0);
});

test('a shifted day the doctor normally has off still has its start', function () {
    $clinic = ltClinic();
    $ids = ltQueue($clinic, [['booked', null, null], ['booked', null, null]]);
    $this->fx()->table('schedule_exceptions')->insert(['id' => (string) Str::uuid(), 'practitioner_id' => $clinic['doctor'], 'date' => $clinic['today'],
        'type' => 'shifted', 'start_time' => '23:59', 'end_time' => '23:59']);
    $this->cleanupFirst(fn () => test()->fx()->table('schedule_exceptions')->where('practitioner_id', $clinic['doctor'])->delete());

    expect(ltPage(ltLink($clinic, $ids[1])))->toContain('الدكتور بيبدأ حوالي')->toMatch('/(11:59 م|12:00 ص)/u');
});

test('the clinic is fresh when any of its devices synced, whichever branch it was registered at', function () {
    $clinic = ltClinic();
    $ids = ltQueue($clinic, ltBusyDay());
    $branch = $this->makeLocation($clinic['orgId'], 'فرع تاني');
    $this->fx()->table('device_syncs')->where('org_id', $clinic['orgId'])->update(['location_id' => $branch]);

    expect(ltPage(ltLink($clinic, $ids[7])))->toContain('اتحدّثت دلوقتي')->toContain('دورك ');
});

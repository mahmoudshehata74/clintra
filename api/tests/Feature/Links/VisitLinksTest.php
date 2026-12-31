<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The confirmation link (SPEC, P9 A): migration 000099, the applier's
 * visit_links rule, LinkPageController with link_page() and link_respond().
 */
function vlClinic(array $visit = []): array
{
    $test = test();
    $credential = makeAuthenticatedDevice();
    $orgId = $credential['orgId'];
    $test->cleanupFirst(function () use ($orgId) {
        $fx = test()->fx();
        $fx->table('sync_ledger')->where('org_id', $orgId)->whereIn('entity', ['visit_links', 'visit_responses'])->delete();
        $fx->table('audit_log')->where('org_id', $orgId)->where('entity', 'visit_links')->delete();
        $fx->table('visit_responses')->where('org_id', $orgId)->delete();
        $fx->table('visit_links')->where('org_id', $orgId)->delete();
    });
    $test->fx()->table('organizations')->where('id', $orgId)->update(['name' => 'عيادة د. أحمد المصري']);
    $test->fx()->table('locations')->where('id', $credential['locationId'])->update(['name' => 'فرع المعادي', 'phone' => '+20221234567']);
    $practitioner = $test->makePractitioner($orgId, $test->makeSpecialtyTemplate(null), 'د. أحمد المصري');
    $patient = $test->makePatient($orgId, 'سلمى حسن');
    $day = now('Africa/Cairo')->addDay()->toDateString();
    $visitId = $test->makeVisit($orgId, $credential['locationId'], $practitioner, $patient, $credential['membershipId'], array_merge([
        // Cairo's own offset that day (summer time moves it): the page reads 3:30 م whatever the season.
        'visit_date' => $day, 'scheduled_at' => Illuminate\Support\Carbon::parse($day.' 15:30', 'Africa/Cairo')->toIso8601String(), 'status' => 'booked',
    ], $visit));

    return compact('credential', 'orgId', 'practitioner', 'patient', 'day', 'visitId');
}

/** A link of the visit as the device writes it, with its token. */
function vlLink(array $clinic, array $overrides = []): array
{
    $token = rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=');
    $row = array_merge([
        'id' => (string) Str::uuid(), 'org_id' => $clinic['orgId'], 'visit_id' => $clinic['visitId'], 'token_hash' => hash('sha256', $token),
        'expires_at' => Illuminate\Support\Carbon::parse($clinic['day'], 'Africa/Cairo')->addDay()->setTime(6, 0)->toIso8601String(),
        'created_by' => $clinic['credential']['membershipId'], 'created_at' => now()->toIso8601String(),
    ], $overrides);

    return [$row, $token];
}

function vlPush(array $clinic, array $row, string $action = 'create'): array
{
    $op = ['op_id' => (string) Str::uuid(), 'entity' => 'visit_links', 'entity_id' => $row['id'], 'action' => $action,
        'payload' => $action === 'delete' ? null : $row, 'created_at' => now()->toIso8601String()];
    if ($action !== 'create') {
        $op['base_rev'] = 1;
    }

    return test()->withToken($clinic['credential']['token'])->postJson('/api/sync/push', ['ops' => [$op]])->assertOk()->json('results.0');
}

/** A link pushed and accepted: its token. */
function vlLinked(array $clinic): string
{
    [$row, $token] = vlLink($clinic);
    expect(vlPush($clinic, $row)['status'])->toBe('accepted');

    return $token;
}

function vlResponses(string $visitId): array
{
    return test()->fx()->table('visit_responses')->where('visit_id', $visitId)->orderBy('created_at')->pluck('response')->all();
}

test('a link is made once by a member of the clinic, for a visit still to come, ending with its day, and never changed', function () {
    $clinic = vlClinic();
    [$row] = vlLink($clinic);
    // A link lives until 06:00 Cairo the morning after its visit's day, not a minute more.
    $sixOClock = Illuminate\Support\Carbon::parse($clinic['day'], 'Africa/Cairo')->addDay()->setTime(6, 0);
    foreach ([['token_hash' => 'ABC'], ['expires_at' => now()->addDays(3)->toIso8601String()], ['expires_at' => now()->subMinute()->toIso8601String()],
        ['expires_at' => $sixOClock->copy()->addMinute()->toIso8601String()],
        ['visit_id' => (string) Str::uuid()]] as $broken) {
        expect(vlPush($clinic, array_merge($row, $broken)))->toMatchArray(['status' => 'rejected', 'reason' => 'visit_link_invalid']);
    }
    expect(vlPush($clinic, array_merge($row, ['created_by' => (string) Str::uuid()]))['reason'])->toBe('actor_not_in_org');
    expect(vlPush($clinic, $row)['status'])->toBe('accepted');
    expect(vlPush($clinic, $row, 'update')['reason'])->toBe('visit_link_immutable');
    expect(vlPush($clinic, $row, 'delete')['reason'])->toBe('visit_link_immutable');

    $cancelled = vlClinic(['status' => 'cancelled', 'cancel_reason' => 'patient']);
    expect(vlPush($cancelled, vlLink($cancelled)[0])['reason'])->toBe('visit_link_invalid');
});

test('the page shows the clinic, the branch and its phone, the day and the time, and never the patient, the doctor or the service', function () {
    $clinic = vlClinic();
    $token = vlLinked($clinic);
    $response = $this->get("/r/{$token}")->assertOk();
    $html = $response->getContent();

    expect($html)->toContain('عيادة د. أحمد المصري')->toContain('فرع المعادي')->toContain('02 2123 4567')
        ->toContain('3:30 م')->toContain('ميعادك')->toContain('هاجي')->toContain('عايز أأجّل')
        ->not->toContain('سلمى')->not->toContain('<script')
        ->and(strlen($html))->toBeLessThan(30 * 1024);
    $response->assertHeader('X-Robots-Tag', 'noindex, nofollow')->assertHeader('Referrer-Policy', 'no-referrer');
    expect($response->headers->get('Cache-Control'))->toContain('no-store');
    expect($response->headers->get('Content-Security-Policy'))->toStartWith("default-src 'none'; style-src 'sha256-")
        ->and($response->headers->get('Set-Cookie'))->toBeNull();
    // Opening it changes nothing (a link preview fetches it).
    expect(vlResponses($clinic['visitId']))->toBe([]);
});

test('an answer is recorded with a null-device ledger row, the latest wins, and the page says so', function () {
    $clinic = vlClinic();
    $token = vlLinked($clinic);
    expect($this->post("/r/{$token}", ['response' => 'coming'])->assertOk()->getContent())->toContain('تمام، مستنيينك');
    expect($this->post("/r/{$token}", ['response' => 'postpone'])->assertOk()->getContent())->toContain('وصلنا طلبك');
    expect($this->get("/r/{$token}")->getContent())->toContain('خلاص، هاجي في ميعادي');
    expect(vlResponses($clinic['visitId']))->toBe(['coming', 'postpone']);
    $ledger = $this->fx()->table('sync_ledger')->where('org_id', $clinic['orgId'])->where('entity', 'visit_responses')->get();
    expect($ledger)->toHaveCount(2)->and($ledger->pluck('device_id')->unique()->all())->toBe([null]);
    $this->post("/r/{$token}", ['response' => 'maybe'])->assertStatus(422);
    expect(vlResponses($clinic['visitId']))->toHaveCount(2);

    // Devices pull them; none may push one.
    $rows = collect($this->withToken($clinic['credential']['token'])->getJson('/api/sync/pull')->assertOk()->json('rows'))->where('entity', 'visit_responses');
    expect($rows)->toHaveCount(2);
    $push = $this->withToken($clinic['credential']['token'])->postJson('/api/sync/push', ['ops' => [[
        'op_id' => (string) Str::uuid(), 'entity' => 'visit_responses', 'entity_id' => (string) Str::uuid(), 'action' => 'create',
        'payload' => ['visit_id' => $clinic['visitId'], 'response' => 'coming'], 'created_at' => now()->toIso8601String(),
    ]]])->json('results.0');
    expect($push['status'])->not->toBe('accepted');
});

test('the same answer as the latest one writes nothing: no second response, no second ledger row', function () {
    $clinic = vlClinic();
    $token = vlLinked($clinic);
    foreach (['coming', 'coming', 'postpone', 'postpone', 'coming'] as $answer) {
        $this->post("/r/{$token}", ['response' => $answer])->assertOk();
    }

    expect(vlResponses($clinic['visitId']))->toBe(['coming', 'postpone', 'coming']);
    expect($this->fx()->table('sync_ledger')->where('org_id', $clinic['orgId'])->where('entity', 'visit_responses')->count())->toBe(3);
    expect($this->get("/r/{$token}")->getContent())->toContain('تمام، مستنيينك');
});

test('an unknown, malformed or expired link, and a visit passed, cancelled or moved, all read the same: gone, with the phone when known', function () {
    $clinic = vlClinic();
    $token = vlLinked($clinic);
    foreach (['unknown' => rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '='), 'malformed' => 'abc'] as $case => $other) {
        $html = $this->get("/r/{$other}")->assertOk()->getContent();
        expect($html)->toContain('اللينك ده خلص')->not->toContain('عيادة د. أحمد المصري');
    }
    foreach ([['status' => 'cancelled', 'cancel_reason' => 'patient'], ['status' => 'rescheduled', 'cancel_reason' => null]] as $change) {
        $this->fx()->table('visits')->where('id', $clinic['visitId'])->update($change);
        $html = $this->get("/r/{$token}")->getContent();
        expect($html)->toContain('اللينك ده خلص')->toContain('02 2123 4567')->not->toContain('هاجي');
        $this->post("/r/{$token}", ['response' => 'coming'])->assertOk();
    }
    expect(vlResponses($clinic['visitId']))->toBe([]);

    // Two days back: yesterday's visit is still the day until 06:00 (LiveTurnPageTest's past-midnight case).
    $past = vlClinic(['visit_date' => now('Africa/Cairo')->subDays(2)->toDateString(), 'scheduled_at' => null]);
    [$row, $pastToken] = vlLink($past, ['expires_at' => now()->addHour()->toIso8601String()]);
    DB::connection('pgsql_fixtures')->table('visit_links')->insert($row);
    expect($this->get("/r/{$pastToken}")->getContent())->toContain('اللينك ده خلص');
    [$expired, $expiredToken] = vlLink($clinic, ['expires_at' => now()->subMinute()->toIso8601String(), 'created_at' => now()->subHour()->toIso8601String()]);
    $this->fx()->table('visits')->where('id', $clinic['visitId'])->update(['status' => 'booked']);
    DB::connection('pgsql_fixtures')->table('visit_links')->insert($expired);
    expect($this->get("/r/{$expiredToken}")->getContent())->toContain('اللينك ده خلص');
});

test('the page is throttled by token: 20 a minute', function () {
    $clinic = vlClinic();
    $token = vlLinked($clinic);
    for ($i = 0; $i < 20; $i++) {
        $this->get("/r/{$token}")->assertOk();
    }
    $this->get("/r/{$token}")->assertStatus(429);
});

test('unknown links are throttled by address, known ones are not: 300 patients behind one address all get their page', function () {
    for ($i = 0; $i < 30; $i++) {
        $this->get('/r/'.str_repeat('A', 21).chr(65 + ($i % 26)))->assertOk();
    }
    $this->get('/r/'.str_repeat('B', 22))->assertStatus(429);

    // The same address, already over its limit for unknown links: every known link still answers.
    $clinic = vlClinic();
    [$row] = vlLink($clinic);
    $tokens = [];
    $rows = [];
    for ($i = 0; $i < 300; $i++) {
        $token = rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=');
        $tokens[] = $token;
        $rows[] = array_merge($row, ['id' => (string) Str::uuid(), 'token_hash' => hash('sha256', $token)]);
    }
    DB::connection('pgsql_fixtures')->table('visit_links')->insert($rows);
    foreach ($tokens as $token) {
        expect($this->get("/r/{$token}")->getStatusCode())->toBe(200);
    }
});

test('a fresh device gets the window\'s links and answers in its bootstrap', function () {
    $clinic = vlClinic();
    $token = vlLinked($clinic);
    $this->post("/r/{$token}", ['response' => 'coming'])->assertOk();
    $rows = collect(drainBootstrap($clinic['credential']['token']));
    expect($rows->where('entity', 'visit_links'))->toHaveCount(1)->and($rows->where('entity', 'visit_responses'))->toHaveCount(1);
    bootstrapPull($clinic['credential']['token'], '19:')->assertOk();
    bootstrapPull($clinic['credential']['token'], '21:')->assertStatus(422);
});


test('a slot booked again for another patient leaves the earlier booking\'s link gone and its answers behind', function () {
    $clinic = vlClinic();
    $token = vlLinked($clinic);
    $this->post("/r/{$token}", ['response' => 'postpone'])->assertOk();
    // The cancelled slot booked again: the same visit row, a new patient and a new booking time.
    $this->fx()->table('visits')->where('id', $clinic['visitId'])->update(['patient_id' => $this->makePatient($clinic['orgId'], 'منى علي'),
        'created_at' => now()->addSecond()->toIso8601String()]);
    expect($this->get("/r/{$token}")->getContent())->toContain('اللينك ده خلص');
    $this->post("/r/{$token}", ['response' => 'coming'])->assertOk();
    expect(vlResponses($clinic['visitId']))->toBe(['postpone']);
});

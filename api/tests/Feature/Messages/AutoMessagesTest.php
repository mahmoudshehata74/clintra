<?php

use App\Support\Messages\FakeMessageProvider;
use App\Support\Messages\MessageWorker;
use App\Support\Messages\WhatsAppCloudProvider;
use Illuminate\Http\Client\Factory;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Automatic messages (SPEC, P9 B): migration 000100, MessageWorker with the
 * fake provider, WhatsAppCloudProvider against a faked HTTP client, and the
 * webhook. Times are pinned: the rules are about Cairo hours.
 */
const AM_SECRET = 'webhook-test-secret-not-real';

/** A clinic with a visit booked at `$created` for `$at`, its patient's phone, and the clinic's switches. */
function amClinic(string $created, string $at, array $settings = ['enabled' => true, 'confirmation' => true, 'reminder' => true], string $phone = '+201005550143'): array
{
    $test = test();
    config(['messages.enabled' => true, 'messages.provider' => 'fake', 'messages.link_base' => 'https://app.example.com',
        'messages.whatsapp.app_secret' => AM_SECRET, 'messages.whatsapp.verify_token' => 'verify-me']);
    FakeMessageProvider::$sent = [];
    $credential = makeAuthenticatedDevice();
    $orgId = $credential['orgId'];
    $test->cleanupFirst(function () use ($orgId) {
        $fx = test()->fx();
        $fx->table('sync_ledger')->where('org_id', $orgId)->whereIn('entity', ['auto_messages', 'visit_links', 'visit_responses', 'patients'])->delete();
        $fx->table('visit_responses')->where('org_id', $orgId)->delete();
        $fx->table('visit_links')->where('org_id', $orgId)->delete();
        $fx->table('auto_messages')->where('org_id', $orgId)->delete();
        $fx->table('clinic_message_settings')->where('org_id', $orgId)->delete();
    });
    $test->fx()->table('organizations')->where('id', $orgId)->update(['name' => 'عيادة النور']);
    $practitioner = $test->makePractitioner($orgId, $test->makeSpecialtyTemplate(null), 'د. أحمد المصري');
    $patient = $test->makePatient($orgId, 'سلمى حسن');
    $test->fx()->table('patients')->where('id', $patient)->update(['phone' => $phone]);
    $at = Carbon::parse($at, 'Africa/Cairo');
    $visit = $test->makeVisit($orgId, $credential['locationId'], $practitioner, $patient, $credential['membershipId'], [
        'visit_date' => $at->toDateString(), 'scheduled_at' => $at->toIso8601String(), 'created_at' => Carbon::parse($created, 'Africa/Cairo')->toIso8601String(),
    ]);
    if ($settings !== []) {
        $test->fx()->table('clinic_message_settings')->insert(['org_id' => $orgId] + $settings);
    }

    return compact('credential', 'orgId', 'patient', 'visit', 'practitioner');
}

function amRows(array $clinic): array
{
    return test()->fx()->table('auto_messages')->where('org_id', $clinic['orgId'])->orderBy('created_at')->get()->map(fn ($row) => (array) $row)->all();
}

function amEnqueue(string $at): int
{
    return (int) DB::connection('pgsql_worker')->selectOne('SELECT messages_enqueue(?::timestamptz) AS n', [Carbon::parse($at, 'Africa/Cairo')->toIso8601String()])->n;
}

/** A webhook payload holding one change whose value is `$value` (the Cloud API's envelope). */
function amEvent(array $value): array
{
    return ['entry' => [['changes' => [['value' => $value]]]]];
}

function amWebhook(array $payload, ?string $secret = AM_SECRET)
{
    $body = json_encode($payload, JSON_UNESCAPED_UNICODE);

    return test()->call('POST', '/api/webhooks/whatsapp', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, (string) $secret)], $body);
}

test('the tables are FORCE RLS, read-only to the app, and a message row holds no body and no phone', function () {
    foreach (['clinic_message_settings', 'auto_messages'] as $table) {
        $flags = $this->asOwner()->selectOne('SELECT relrowsecurity, relforcerowsecurity FROM pg_class WHERE relname = ?', [$table]);
        expect([$flags->relrowsecurity, $flags->relforcerowsecurity])->toBe([true, true]);
        $grants = collect($this->asOwner()->select("SELECT privilege_type FROM information_schema.role_table_grants WHERE table_name = ? AND grantee = 'clintra_app'", [$table]))
            ->pluck('privilege_type')->all();
        expect($grants)->toBe(['SELECT']);
    }
    $columns = collect($this->asOwner()->select("SELECT column_name FROM information_schema.columns WHERE table_name = 'auto_messages'"))->pluck('column_name')->all();
    expect($columns)->not->toContain('body')->not->toContain('phone');
});

test('a confirmation is queued two minutes after booking for a visit at least three hours away, once; a moved visit is told again', function () {
    $clinic = amClinic('2026-12-28 11:00', '2026-12-29 17:30');
    expect(amEnqueue('2026-12-28 11:01'))->toBe(0);
    expect(amEnqueue('2026-12-28 11:03'))->toBe(1);
    expect(amEnqueue('2026-12-28 11:10'))->toBe(0);
    $this->fx()->table('visits')->where('id', $clinic['visit'])->update(['scheduled_at' => Carbon::parse('2026-12-29 18:00', 'Africa/Cairo')->toIso8601String()]);
    expect(amEnqueue('2026-12-28 11:20'))->toBe(1);
    expect(array_column(amRows($clinic), 'template_key'))->toBe(['booking_confirmation', 'booking_confirmation']);

    $soon = amClinic('2026-12-28 11:00', '2026-12-28 13:30');
    amEnqueue('2026-12-28 11:03');
    expect(amRows($soon))->toBe([]);
    $off = amClinic('2026-12-28 11:00', '2026-12-29 17:30', ['enabled' => false, 'confirmation' => true, 'reminder' => true]);
    amEnqueue('2026-12-28 11:03');
    expect(amRows($off))->toBe([]);
    $none = amClinic('2026-12-28 11:00', '2026-12-29 17:30', []);
    amEnqueue('2026-12-28 11:03');
    expect(amRows($none))->toBe([]);
});

test('a reminder is queued from 18:00 Cairo the evening before, never after 21:00', function () {
    $clinic = amClinic('2026-12-20 11:00', '2026-12-29 17:30', ['enabled' => true, 'confirmation' => false, 'reminder' => true]);
    amEnqueue('2026-12-28 17:59');
    expect(amRows($clinic))->toBe([]);
    amEnqueue('2026-12-28 18:00');
    expect(array_column(amRows($clinic), 'template_key'))->toBe(['appointment_reminder']);
    $late = amClinic('2026-12-20 11:00', '2026-12-29 17:30', ['enabled' => true, 'confirmation' => false, 'reminder' => true]);
    amEnqueue('2026-12-28 21:05');
    expect(amRows($late))->toBe([]);
});

test('the worker sends what is due with the clinic, the day, the time, the doctor and a working link, never the patient\'s name', function () {
    $clinic = amClinic('2026-12-28 11:00', '2026-12-29 17:30');
    $this->travelTo(Carbon::parse('2026-12-28 11:05', 'Africa/Cairo'));
    expect(app(MessageWorker::class)->runOnce())->toBeTrue();

    $row = amRows($clinic)[0];
    expect([$row['status'], $row['reason']])->toBe(['sent', null])->and($row['provider_message_id'])->toStartWith('wamid.fake-');
    [$sent] = FakeMessageProvider::$sent;
    expect($sent['to'])->toBe('+201005550143')->and($sent['kind'])->toBe('booking_confirmation')
        ->and(array_slice($sent['parameters'], 0, 4))->toBe(['عيادة النور', 'الثلاثاء 29 ديسمبر', '5:30 م', 'د. أحمد المصري'])
        ->and(implode(' ', $sent['parameters']))->not->toContain('سلمى');
    expect($sent['parameters'][5])->toMatch('~^https://app\.example\.com/r/[A-Za-z0-9_-]{22}$~');
    $token = substr($sent['parameters'][5], strlen('https://app.example.com/r/'));
    expect($this->fx()->table('visit_links')->where('token_hash', hash('sha256', $token))->value('visit_id'))->toBe($clinic['visit']);
    $this->travelBack();
    expect($this->get("/r/{$token}")->assertOk()->getContent())->toContain('عيادة النور');
    // Devices pull the row; nothing pushes one.
    $rows = collect($this->withToken($clinic['credential']['token'])->getJson('/api/sync/pull')->json('rows'))->where('entity', 'auto_messages');
    expect($rows)->not->toBeEmpty()->and($rows->last()['payload'])->not->toHaveKey('phone');
});

test('nothing goes between 21:00 and 10:00, and each refusal at the claim is the row\'s reason', function (array $change, string $reason) {
    $clinic = amClinic('2026-12-28 11:00', '2026-12-29 17:30');
    amEnqueue('2026-12-28 11:05');
    $this->travelTo(Carbon::parse('2026-12-28 21:30', 'Africa/Cairo'));
    expect(app(MessageWorker::class)->runOnce())->toBeFalse();
    expect(amRows($clinic)[0]['status'])->toBe('queued');

    foreach ($change as $table => $values) {
        $key = $table === 'clinic_message_settings' ? 'org_id' : 'id';
        $id = match ($table) { 'patients' => $clinic['patient'], 'visits' => $clinic['visit'], default => $clinic['orgId'] };
        $this->fx()->table($table)->where($key, $id)->update($values);
    }
    $this->travelTo(Carbon::parse('2026-12-29 10:05', 'Africa/Cairo'));
    app(MessageWorker::class)->runOnce();
    expect([amRows($clinic)[0]['status'], amRows($clinic)[0]['reason']])->toBe(['skipped', $reason]);
    expect(FakeMessageProvider::$sent)->toBe([]);
})->with([
    'opted out' => [['patients' => ['messages_opt_out' => true]], 'opted_out'],
    'no phone' => [['patients' => ['phone' => null]], 'no_phone'],
    'turned off' => [['clinic_message_settings' => ['confirmation' => false]], 'turned_off'],
    'cancelled' => [['visits' => ['status' => 'cancelled', 'cancel_reason' => 'patient']], 'visit_changed'],
    'cap reached' => [['clinic_message_settings' => ['monthly_cap' => 0]], 'cap_reached'],
]);

test('a send the provider refuses is failed with its reason', function () {
    $clinic = amClinic('2026-12-28 11:00', '2026-12-29 17:30', phone: '+201005550000');
    $this->travelTo(Carbon::parse('2026-12-28 11:05', 'Africa/Cairo'));
    app(MessageWorker::class)->runOnce();
    expect([amRows($clinic)[0]['status'], amRows($clinic)[0]['reason']])->toBe(['failed', 'http']);
});

test('the kill switch, a missing link address, or the fake provider outside testing send nothing', function () {
    $clinic = amClinic('2026-12-28 11:00', '2026-12-29 17:30');
    $this->travelTo(Carbon::parse('2026-12-28 11:05', 'Africa/Cairo'));
    config(['messages.enabled' => false]);
    expect(app(MessageWorker::class)->runOnce())->toBeFalse();
    config(['messages.enabled' => true, 'messages.link_base' => 'http://insecure.example.com']);
    expect(app(MessageWorker::class)->runOnce())->toBeFalse();
    config(['messages.link_base' => 'https://app.example.com']);
    app()->detectEnvironment(fn () => 'production');
    try {
        expect(app(MessageWorker::class)->runOnce())->toBeFalse();
    } finally {
        app()->detectEnvironment(fn () => 'testing');
    }
    expect(amRows($clinic))->toBe([])->and(FakeMessageProvider::$sent)->toBe([]);
});

test('the webhook answers the handshake only with the verify token, and takes no event without a valid signature', function () {
    amClinic('2026-12-28 11:00', '2026-12-29 17:30');
    $this->get('/api/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=verify-me&hub.challenge=1158201444')->assertOk()->assertSee('1158201444');
    $this->get('/api/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=wrong&hub.challenge=1158201444')->assertForbidden();
    amWebhook(['entry' => []], 'another-secret')->assertForbidden();
    $this->postJson('/api/webhooks/whatsapp', ['entry' => []])->assertForbidden();
    amWebhook(['entry' => []])->assertOk();
});

test('statuses move a sent message forward only; a button reply is the visit\'s answer once; "وقف" stops the patient\'s messages', function () {
    $clinic = amClinic('2026-12-28 11:00', '2026-12-29 17:30');
    $this->travelTo(Carbon::parse('2026-12-28 11:05', 'Africa/Cairo'));
    app(MessageWorker::class)->runOnce();
    $this->travelBack();
    $wamid = amRows($clinic)[0]['provider_message_id'];
    $status = fn (string $state) => amEvent(['messaging_product' => 'whatsapp', 'statuses' => [
        ['id' => $wamid, 'status' => $state, 'recipient_id' => '201005550143', 'timestamp' => '1']]]);

    amWebhook($status('read'))->assertOk();
    amWebhook($status('delivered'))->assertOk();
    expect(amRows($clinic)[0]['status'])->toBe('read');

    $reply = amEvent(['messaging_product' => 'whatsapp', 'messages' => [
        ['from' => '201005550143', 'id' => 'wamid.reply-1', 'timestamp' => '2', 'type' => 'button', 'context' => ['id' => $wamid],
            'button' => ['payload' => 'عايز أأجّل', 'text' => 'عايز أأجّل']]]]);
    amWebhook($reply)->assertOk();
    amWebhook($reply)->assertOk();
    expect($this->fx()->table('visit_responses')->where('visit_id', $clinic['visit'])->pluck('response')->all())->toBe(['postpone']);

    $stop = amEvent(['messages' => [['from' => '201005550143', 'id' => 'wamid.stop', 'type' => 'text', 'text' => ['body' => 'وقف']]]]);
    amWebhook($stop)->assertOk();
    expect((bool) $this->fx()->table('patients')->where('id', $clinic['patient'])->value('messages_opt_out'))->toBeTrue();
});

test('a full run logs no phone, name, token or secret', function () {
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged) {
        $logged[] = $event->message.json_encode($event->context, JSON_UNESCAPED_UNICODE);
    });
    $clinic = amClinic('2026-12-28 11:00', '2026-12-29 17:30');
    $this->travelTo(Carbon::parse('2026-12-28 11:05', 'Africa/Cairo'));
    app(MessageWorker::class)->runOnce();
    $this->travelBack();
    amWebhook(amEvent(['statuses' => [['id' => amRows($clinic)[0]['provider_message_id'], 'status' => 'delivered']]]));
    $text = implode("\n", $logged);
    foreach (['01005550143', '201005550143', 'سلمى', AM_SECRET] as $secret) {
        expect(str_contains($text, $secret))->toBeFalse($secret);
    }
});

test('the WhatsApp Cloud provider sends the approved template with body parameters, and is unavailable without its configuration', function () {
    Http::fake(['*' => Http::response(['messaging_product' => 'whatsapp', 'messages' => [['id' => 'wamid.HBgM']]])]);
    $provider = new WhatsAppCloudProvider(app(Factory::class), 'v23.0', '1234567890', 'token-not-real',
        ['booking_confirmation' => 'clintra_confirm', 'appointment_reminder' => 'clintra_remind']);
    $result = $provider->send('+201005550143', 'booking_confirmation', ['عيادة النور', 'الثلاثاء 29 ديسمبر']);
    expect([$result->ok, $result->messageId])->toBe([true, 'wamid.HBgM']);
    Http::assertSent(function ($request) {
        $body = $request->data();

        return $request->url() === 'https://graph.facebook.com/v23.0/1234567890/messages'
            && $request->header('Authorization') === ['Bearer token-not-real']
            && $body['messaging_product'] === 'whatsapp' && $body['type'] === 'template' && $body['to'] === '+201005550143'
            && $body['template']['name'] === 'clintra_confirm' && $body['template']['language'] === ['code' => 'ar']
            && $body['template']['components'] === [['type' => 'body', 'parameters' => [['type' => 'text', 'text' => 'عيادة النور'], ['type' => 'text', 'text' => 'الثلاثاء 29 ديسمبر']]]];
    });
    expect((new WhatsAppCloudProvider(app(Factory::class), 'v23.0', null, 'x', []))->available())->toBeFalse();
    // A missing template stops that kind only.
    $partial = new WhatsAppCloudProvider(app(Factory::class), 'v23.0', '1234567890', 'token-not-real', ['turn_near' => 'clintra_turn_near']);
    expect([$partial->available(), $partial->supports('turn_near'), $partial->supports('booking_confirmation')])->toBe([true, true, false])
        ->and($partial->send('+201005550143', 'booking_confirmation', [])->reason)->toBe('unavailable');

    foreach ([429 => 'rate_limited', 503 => 'server', 400 => 'http', 200 => 'unknown'] as $code => $reason) {
        // A client of its own each time: a fake's first catch-all stub would answer every later request.
        $http = new Factory;
        $http->fake(['*' => $http->response(['error' => ['message' => 'no']], $code)]);
        $failing = new WhatsAppCloudProvider($http, 'v23.0', '1234567890', 'token-not-real',
            ['booking_confirmation' => 'clintra_confirm', 'appointment_reminder' => 'clintra_remind']);
        expect($failing->send('+201005550143', 'appointment_reminder', [])->reason)->toBe($reason);
    }
});


test('a slot booked again is a new booking: its own message, and the earlier booking\'s queued one is not sent', function () {
    $clinic = amClinic('2026-12-28 11:00', '2026-12-29 17:30');
    amEnqueue('2026-12-28 11:05');
    $other = $this->makePatient($clinic['orgId'], 'منى علي');
    $this->fx()->table('patients')->where('id', $other)->update(['phone' => '+201112223334']);
    $this->fx()->table('visits')->where('id', $clinic['visit'])->update(['patient_id' => $other,
        'created_at' => Carbon::parse('2026-12-28 12:00', 'Africa/Cairo')->toIso8601String()]);
    $this->travelTo(Carbon::parse('2026-12-28 12:05', 'Africa/Cairo'));
    app(MessageWorker::class)->runOnce();
    $rows = amRows($clinic);
    expect(array_map(fn ($row) => [$row['patient_id'], $row['status'], $row['reason']], $rows))->toBe([
        [$clinic['patient'], 'skipped', 'visit_changed'], [$other, 'sent', null],
    ]);
    expect(array_column(FakeMessageProvider::$sent, 'to'))->toBe(['+201112223334']);
});

test('a claim the worker never finished is failed as unknown, never sent twice', function () {
    $clinic = amClinic('2026-12-28 11:00', '2026-12-29 17:30');
    amEnqueue('2026-12-28 11:05');
    DB::connection('pgsql_worker')->selectOne('SELECT messages_claim(?::timestamptz, ?) AS job',
        [Carbon::parse('2026-12-28 11:06', 'Africa/Cairo')->toIso8601String(), hash('sha256', 'a-token')]);
    $this->travelTo(Carbon::parse('2026-12-28 11:20', 'Africa/Cairo'));
    app(MessageWorker::class)->runOnce();
    expect([amRows($clinic)[0]['status'], amRows($clinic)[0]['reason']])->toBe(['failed', 'unknown'])->and(FakeMessageProvider::$sent)->toBe([]);
});

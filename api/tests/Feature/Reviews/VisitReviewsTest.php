<?php

use App\Support\Reviews\ReviewWorker;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\Support\IdentityHarness;

/**
 * The visit review (AI.md): migration 000098, ReviewController, ReviewWorker
 * against the fake provider, and the consent's sync rule.
 */
const VR_COMPLAINT = 'تعب وخمول، ووزنها زاد 6 كيلو في 3 شهور';

/** A visit in the room with its form written, the patient's consent and the clinic's mode set. */
function vrClinic(array $options = []): array
{
    $test = test();
    config(['reviews.enabled' => $options['enabled'] ?? true, 'reviews.provider' => 'fake']);
    $credential = makeAuthenticatedDevice();
    $orgId = $credential['orgId'];
    $test->cleanupFirst(fn () => vrForget($orgId));
    $templateId = $test->makeSpecialtyTemplate(null);
    $practitionerId = $test->makePractitioner($orgId, $templateId, 'doctor');
    $otherPractitionerId = $test->makePractitioner($orgId, $templateId, 'other doctor');
    $doctorId = $test->makeMembership($test->makeUser('doctor'), $orgId, ['role' => 'practitioner', 'practitioner_id' => $practitionerId]);
    $patientId = $test->makePatient($orgId, 'سلمى حسن');
    $test->fx()->table('patients')->where('id', $patientId)->update(['phone' => '01005550143', 'gender' => 'female', 'birth_year' => (int) now('Africa/Cairo')->format('Y') - 34]);
    $definitionId = $test->makeFormDefinition($templateId);
    $visitId = vrVisit($orgId, $credential, $practitionerId, $patientId, $definitionId, $options['form'] ?? [
        'complaint' => VR_COMPLAINT.' fake:'.($options['scenario'] ?? 'none'), 'diagnosis' => 'أنيميا', 'pulse' => 58, 'weight' => 74,
    ]);
    // array_key_exists, not ??: an explicit null means no consent recorded, and no settings row.
    $consent = array_key_exists('consent', $options) ? $options['consent'] : 'yes';
    if ($consent !== null) {
        $test->fx()->table('patient_clinical_profiles')->insert([
            'id' => (string) Str::uuid(), 'org_id' => $orgId, 'patient_id' => $patientId, 'allergies' => json_encode(['بنسلين']),
            'no_known_allergies' => false, 'chronic_conditions' => json_encode(['ضغط']), 'current_medications' => json_encode([['name' => 'Amlodipine', 'dose' => '5mg']]),
            'updated_by' => $doctorId, 'updated_at' => now()->toIso8601String(), 'rev' => 1,
            'review_consent' => $consent, 'review_consent_by' => $doctorId, 'review_consent_at' => now()->toIso8601String(),
        ]);
    }
    $mode = array_key_exists('mode', $options) ? $options['mode'] : 'visible';
    if ($mode !== null) {
        $test->fx()->table('clinic_review_settings')->insert(['org_id' => $orgId, 'mode' => $mode, 'monthly_cap' => $options['cap'] ?? 500]);
    }

    return compact('credential', 'orgId', 'templateId', 'practitionerId', 'otherPractitionerId', 'doctorId', 'patientId', 'definitionId', 'visitId');
}

function vrVisit(string $orgId, array $credential, string $practitionerId, string $patientId, string $definitionId, array $form, array $overrides = []): string
{
    $test = test();
    $visitId = $test->makeVisit($orgId, $credential['locationId'], $practitionerId, $patientId, $credential['membershipId'],
        array_merge(['status' => 'in_room'], array_diff_key($overrides, ['status' => true])));
    $test->fx()->table('visit_form_data')->insert(['id' => (string) Str::uuid(), 'visit_id' => $visitId, 'form_definition_id' => $definitionId, 'data' => json_encode($form)]);
    if (isset($overrides['status'])) {
        $test->fx()->table('visits')->where('id', $visitId)->update(['status' => $overrides['status']]);
    }

    return $visitId;
}

/** A live support session's token on the clinic (as AttachmentsTest makes one). */
function vrSupportToken(array $clinic): string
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
        test()->fx()->table('personal_access_tokens')->where('tokenable_id', $id)->delete();
        test()->fx()->table('device')->where('id', $id)->delete();
    });

    return (new App\Models\Device(['id' => $id]))->createToken('support', ['membership:'.$credential['membershipId'], 'support:read-only'],
        now()->addHour())->plainTextToken;
}

/** A GET in an enforced clinic, with the device's and the person's proofs over the empty body. */
function vrEnforcedGet(array $org, array $credential, string $uri)
{
    test()->flushHeaders();

    return test()->call('GET', $uri, [], [], [], ['HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$org['token'],
        'HTTP_X_CLINTRA_DEVICE_PROOF' => IdentityHarness::deviceProof($org['deviceKey'], 'GET', $uri, ''),
        'HTTP_X_CLINTRA_PERSON_PROOF' => IdentityHarness::personProof($credential, 'GET', $uri, '')], '');
}

function vrForget(string $orgId): void
{
    $fx = test()->fx();
    $fx->table('visit_review_marks')->where('org_id', $orgId)->delete();
    // Visits are the fixtures' to delete; their form rows (no cascade) go first.
    $fx->table('visit_form_data')->whereIn('visit_id', $fx->table('visits')->where('org_id', $orgId)->pluck('id')->all())->delete();
    $fx->table('visit_reviews')->where('org_id', $orgId)->delete();
    $fx->table('clinic_review_settings')->where('org_id', $orgId)->delete();
    $fx->table('audit_log')->where('org_id', $orgId)->where('entity', 'patient_clinical_profiles')->delete();
    $fx->table('sync_ledger')->where('org_id', $orgId)->where('entity', 'patient_clinical_profiles')->delete();
    $fx->table('patient_clinical_profiles')->where('org_id', $orgId)->delete();
}

function vrRequest(array $clinic, ?string $id = null, ?string $by = null, ?string $visitId = null)
{
    return test()->withToken($clinic['credential']['token'])->postJson('/api/visits/'.($visitId ?? $clinic['visitId']).'/reviews',
        ['id' => $id ?? (string) Str::uuid(), 'requested_by' => $by ?? $clinic['doctorId']]);
}

function vrShow(array $clinic, string $id)
{
    return test()->withToken($clinic['credential']['token'])->getJson("/api/reviews/{$id}");
}

/** The worker's step until the queue is empty. */
function vrWork(): int
{
    $handled = 0;
    while (app(ReviewWorker::class)->runOnce()) {
        $handled++;
    }

    return $handled;
}

function vrStored(string $id): object
{
    return test()->fx()->table('visit_reviews')->where('id', $id)->first();
}

test('the tables are FORCE RLS; the API inserts reviews and marks, changes a review only to cancel it, and never writes the settings', function () {
    foreach (['clinic_review_settings', 'visit_reviews', 'visit_review_marks'] as $table) {
        $flags = $this->asOwner()->selectOne('SELECT relrowsecurity, relforcerowsecurity FROM pg_class WHERE relname = ?', [$table]);
        expect([$flags->relrowsecurity, $flags->relforcerowsecurity])->toBe([true, true]);
    }
    $tableGrants = fn (string $table) => collect($this->asOwner()->select(
        "SELECT privilege_type FROM information_schema.role_table_grants WHERE table_name = ? AND grantee = 'clintra_app'", [$table]))
        ->pluck('privilege_type')->sort()->values()->all();
    expect($tableGrants('clinic_review_settings'))->toBe(['SELECT'])
        ->and($tableGrants('visit_reviews'))->toBe(['INSERT', 'SELECT'])
        ->and($tableGrants('visit_review_marks'))->toBe(['INSERT', 'SELECT']);
    $updates = collect($this->asOwner()->select(
        "SELECT column_name FROM information_schema.column_privileges WHERE table_name = 'visit_reviews' AND grantee = 'clintra_app' AND privilege_type = 'UPDATE'"))
        ->pluck('column_name')->sort()->values()->all();
    expect($updates)->toBe(['finished_at', 'input', 'status']);
});

test('a review is built from the server\'s rows without the patient\'s name or phone, answered by the worker, and keeps only its input\'s hash', function () {
    $clinic = vrClinic(['form' => ['complaint' => 'سلمى بتشتكي من تعب، تليفونها 0100 555 0143', 'diagnosis' => 'أنيميا', 'pulse' => 58]]);
    $id = (string) Str::uuid();

    $response = vrRequest($clinic, $id)->assertStatus(202);
    expect($response->json('review.status'))->toBe('queued')->and($response->json('review'))->not->toHaveKey('input');
    $stored = vrStored($id);
    $input = json_decode($stored->input, true);
    expect($input['complaint'])->toBe('[محذوف] بتشتكي من تعب، تليفونها [محذوف]')
        ->and($input['age'])->toBe('34 سنة')->and($input['sex'])->toBe('female')
        ->and($input['allergies'])->toBe(['بنسلين'])->and($input['vitals'])->toBe(['pulse' => 58])
        ->and($input['doctor_impression'])->toBe('أنيميا')
        // Postgres orders a jsonb value's keys its own way: the hash is of the input as built (`changed` below compares it).
        ->and($stored->input_hash)->toMatch('/^[0-9a-f]{64}$/')
        ->and([$stored->requested_by, $stored->mode, $stored->provider, $stored->prompt_version])->toBe([$clinic['doctorId'], 'visible', 'fake', 'v1']);

    expect(vrWork())->toBe(1);
    $done = vrStored($id);
    expect([$done->status, $done->input, $done->input_hash, $done->model])->toBe(['done', null, $stored->input_hash, 'fake-1'])
        ->and($done->input_tokens)->toBeGreaterThan(0);
    $review = vrShow($clinic, $id)->assertOk()->json('review');
    expect($review['status'])->toBe('done')->and($review['result']['suggestions'][0]['diagnosis'])->toBe('أنيميا')
        ->and($review['changed'])->toBeFalse()->and($review)->not->toHaveKey('input');
});

test('the input carries the specialty form as label and value, and the last completed visits newest first', function () {
    $clinic = vrClinic();
    $specialty = $this->makeSpecialtyTemplate($clinic['orgId'], 'skin');
    $definition = $this->makeFormDefinition($specialty, ['schema' => json_encode(['version' => 2, 'fields' => [
        ['key' => 'site', 'label' => 'المكان', 'type' => 'text'], ['key' => 'itch', 'label' => 'هرش', 'type' => 'yesno'],
        ['key' => 'pain', 'label' => 'الألم', 'type' => 'scale'], ['key' => 'note', 'label' => 'عنوان', 'type' => 'heading'],
    ]])]);
    $this->fx()->table('visit_form_data')->insert(['id' => (string) Str::uuid(), 'visit_id' => $clinic['visitId'], 'form_definition_id' => $definition,
        'data' => json_encode(['site' => 'الدراع', 'itch' => true, 'pain' => 4])]);
    foreach ([[120, 'صداع'], [30, 'كحة']] as [$daysAgo, $complaint]) {
        vrVisit($clinic['orgId'], $clinic['credential'], $clinic['practitionerId'], $clinic['patientId'], $clinic['definitionId'],
            ['complaint' => $complaint, 'diagnosis' => 'برد', 'weight' => 70], ['visit_date' => now('Africa/Cairo')->subDays($daysAgo)->toDateString(), 'status' => 'completed', 'position' => $daysAgo]);
    }
    $id = (string) Str::uuid();
    vrRequest($clinic, $id)->assertStatus(202);
    $input = json_decode(vrStored($id)->input, true);

    // As a map: Postgres keeps a jsonb value's keys in its own order.
    expect($input['specialty'])->toHaveCount(3)->toMatchArray(['المكان' => 'الدراع', 'هرش' => 'أيوه', 'الألم' => '4 من 10'])
        ->and(array_column($input['past_visits'], 'complaint'))->toBe(['كحة', 'صداع'])
        ->and($input['past_visits'][0])->toHaveCount(4)->toMatchArray(['months_ago' => 0, 'complaint' => 'كحة', 'diagnosis' => 'برد', 'weight' => 70]);
});

test('another clinic sees neither the visit nor the review', function () {
    $clinic = vrClinic();
    $other = vrClinic();
    $id = (string) Str::uuid();
    vrRequest($clinic, $id)->assertStatus(202);

    vrShow($other, $id)->assertNotFound();
    $this->withToken($other['credential']['token'])->postJson("/api/reviews/{$id}/cancel", ['by' => $other['doctorId']])->assertNotFound();
    vrRequest($other, null, $other['doctorId'], $clinic['visitId'])->assertNotFound();
    $this->withToken($other['credential']['token'])->getJson("/api/visits/{$clinic['visitId']}/reviews")->assertNotFound();
    expect($this->fx()->table('visit_reviews')->where('org_id', $other['orgId'])->count())->toBe(0);
});

test('the front desk, another doctor and a support session cannot ask; only who reads clinical text reads one', function () {
    $clinic = vrClinic();
    $desk = $this->makeMembership($this->makeUser('desk'), $clinic['orgId'], ['role' => 'assistant']);
    $other = $this->makeMembership($this->makeUser('other'), $clinic['orgId'], ['role' => 'practitioner', 'practitioner_id' => $clinic['otherPractitionerId']]);

    vrRequest($clinic, null, $desk)->assertForbidden()->assertJsonPath('error', 'permission_denied');
    vrRequest($clinic, null, $other)->assertForbidden()->assertJsonPath('error', 'permission_denied');
    // The owner is not this visit's doctor either.
    vrRequest($clinic, null, $clinic['credential']['membershipId'])->assertForbidden();
    $support = vrSupportToken($clinic);
    $this->withToken($support)->postJson("/api/visits/{$clinic['visitId']}/reviews", ['id' => (string) Str::uuid(), 'requested_by' => $clinic['doctorId']])
        ->assertForbidden();
    $id = (string) Str::uuid();
    vrRequest($clinic, $id)->assertStatus(202);
    $this->withToken($support)->getJson("/api/reviews/{$id}")->assertForbidden();
    $this->withToken($support)->getJson("/api/visits/{$clinic['visitId']}/reviews")->assertForbidden();
    $this->withToken($clinic['credential']['token'])->postJson("/api/reviews/{$id}/cancel", ['by' => $other])->assertForbidden();
    expect($this->fx()->table('visit_reviews')->where('org_id', $clinic['orgId'])->count())->toBe(1);
});

test('in an enforced clinic the proven person must be the visit\'s doctor, and the front desk reads no review', function () {
    config(['reviews.enabled' => true, 'reviews.provider' => 'fake']);
    $org = IdentityHarness::org(enforced: true);
    $this->cleanupFirst(fn () => vrForget($org['orgId']));
    $template = $this->makeSpecialtyTemplate(null);
    $practitioner = $this->makePractitioner($org['orgId'], $template, 'doctor');
    $doctorId = IdentityHarness::member($org, 'practitioner', ['clinical.view'], null, null, ['practitioner_id' => $practitioner]);
    $doctor = IdentityHarness::credential($org, $doctorId);
    $deskId = IdentityHarness::member($org, 'assistant', []);
    $desk = IdentityHarness::credential($org, $deskId);
    $patient = $this->makePatient($org['orgId'], 'سلمى حسن');
    $visit = vrVisit($org['orgId'], ['locationId' => $org['locationId'], 'membershipId' => $org['ownerId']], $practitioner, $patient,
        $this->makeFormDefinition($template), ['complaint' => VR_COMPLAINT, 'diagnosis' => 'أنيميا']);
    $this->fx()->table('patient_clinical_profiles')->insert(['id' => (string) Str::uuid(), 'org_id' => $org['orgId'], 'patient_id' => $patient,
        'allergies' => '[]', 'no_known_allergies' => true, 'chronic_conditions' => '[]', 'current_medications' => '[]', 'updated_by' => $doctorId,
        'updated_at' => now()->toIso8601String(), 'rev' => 1, 'review_consent' => 'yes', 'review_consent_by' => $doctorId, 'review_consent_at' => now()->toIso8601String()]);
    $this->fx()->table('clinic_review_settings')->insert(['org_id' => $org['orgId'], 'mode' => 'visible', 'monthly_cap' => 10]);
    $id = (string) Str::uuid();

    // The desk naming the doctor is not the doctor.
    IdentityHarness::send($org, 'POST', "/api/visits/{$visit}/reviews", ['id' => $id, 'requested_by' => $doctorId], $desk)->assertForbidden();
    IdentityHarness::send($org, 'POST', "/api/visits/{$visit}/reviews", ['id' => $id, 'requested_by' => $doctorId], $doctor)->assertStatus(202);
    vrEnforcedGet($org, $desk, "/api/reviews/{$id}")->assertForbidden();
    vrEnforcedGet($org, $doctor, "/api/reviews/{$id}")->assertOk()->assertJsonPath('review.status', 'queued');
});

test('no consent, a refusal or a withdrawn consent stops a review', function () {
    vrRequest(vrClinic(['consent' => null]))->assertStatus(409)->assertJsonPath('error', 'no_consent');
    vrRequest(vrClinic(['consent' => 'no']))->assertStatus(409)->assertJsonPath('error', 'consent_refused');

    $clinic = vrClinic();
    vrRequest($clinic)->assertStatus(202);
    vrWork();
    $this->fx()->table('patient_clinical_profiles')->where('patient_id', $clinic['patientId'])->update(['review_consent' => 'no', 'review_consent_at' => now()->toIso8601String()]);
    vrRequest($clinic)->assertStatus(409)->assertJsonPath('error', 'consent_refused');
});

test('a clinic whose mode is off, or every clinic under the kill switch, asks nothing and reads as off', function () {
    $off = vrClinic(['mode' => null]);
    vrRequest($off)->assertStatus(409)->assertJsonPath('error', 'review_off');
    $this->withToken($off['credential']['token'])->getJson('/api/reviews/settings')->assertOk()->assertJson(['mode' => 'off']);

    $killed = vrClinic(['enabled' => false]);
    vrRequest($killed)->assertStatus(409)->assertJsonPath('error', 'review_off');
    $this->withToken($killed['credential']['token'])->getJson('/api/reviews/settings')->assertOk()->assertJson(['mode' => 'off', 'available' => false]);
    expect($this->fx()->table('visit_reviews')->whereIn('org_id', [$off['orgId'], $killed['orgId']])->count())->toBe(0);
});

test('a review from the last evening of the previous Cairo month does not count against this month', function () {
    $clinic = vrClinic(['cap' => 2]);
    $id = (string) Str::uuid();
    vrRequest($clinic, $id)->assertStatus(202);
    vrWork();
    $this->fx()->table('visit_reviews')->where('id', $id)
        ->update(['created_at' => now('Africa/Cairo')->startOfMonth()->subHour()->toIso8601String()]);
    $this->withToken($clinic['credential']['token'])->getJson('/api/reviews/settings')->assertOk()->assertJsonPath('remaining', 2);
});

test('a real provider without a model is unavailable before anything is queued', function () {
    $clinic = vrClinic();
    config(['reviews.provider' => 'anthropic', 'reviews.model' => null]);
    vrRequest($clinic)->assertStatus(503)->assertJsonPath('error', 'review_unavailable');
});

test('the month\'s cap and 5 per visit are held, and the settings say how many are left and when they come back', function () {
    $clinic = vrClinic(['cap' => 2]);
    $this->withToken($clinic['credential']['token'])->getJson('/api/reviews/settings')->assertOk()
        ->assertJson(['mode' => 'visible', 'available' => true, 'remaining' => 2, 'resets_on' => now('Africa/Cairo')->startOfMonth()->addMonth()->toDateString()]);
    vrRequest($clinic)->assertStatus(202);
    vrWork();
    vrRequest($clinic)->assertStatus(202);
    vrWork();
    vrRequest($clinic)->assertStatus(409)->assertJson(['error' => 'cap_reached', 'resets_on' => now('Africa/Cairo')->startOfMonth()->addMonth()->toDateString()]);
    $this->withToken($clinic['credential']['token'])->getJson('/api/reviews/settings')->assertJsonPath('remaining', 0);

    $visitCap = vrClinic(['cap' => 100]);
    for ($i = 0; $i < 5; $i++) {
        vrRequest($visitCap)->assertStatus(202);
        vrWork();
    }
    vrRequest($visitCap)->assertStatus(409)->assertJsonPath('error', 'visit_cap_reached');
});

test('a double tap is one review; a second request while one runs is refused', function () {
    $clinic = vrClinic();
    $id = (string) Str::uuid();
    vrRequest($clinic, $id)->assertStatus(202);
    vrRequest($clinic, $id)->assertStatus(202)->assertJsonPath('review.id', $id);
    expect($this->fx()->table('visit_reviews')->where('visit_id', $clinic['visitId'])->count())->toBe(1);
    vrRequest($clinic)->assertStatus(409)->assertJsonPath('error', 'review_running');
});

test('a visit that is closed, or a form without complaint and first impression, is not reviewed', function () {
    $clinic = vrClinic(['form' => ['complaint' => VR_COMPLAINT, 'diagnosis' => '']]);
    vrRequest($clinic)->assertStatus(422)->assertJsonPath('error', 'not_ready');
    $this->fx()->table('visits')->where('id', $clinic['visitId'])->update(['status' => 'completed']);
    vrRequest($clinic)->assertStatus(409)->assertJsonPath('error', 'visit_closed');
});

test('the provider\'s failures end the review with a named reason, a 429 or a rejected answer tried once more', function (string $scenario, string $failure, int $calls) {
    $clinic = vrClinic(['scenario' => $scenario]);
    $id = (string) Str::uuid();
    vrRequest($clinic, $id)->assertStatus(202);
    vrWork();
    $stored = vrStored($id);

    expect([$stored->status, $stored->failure, $stored->result, $stored->input])->toBe(['failed', $failure, null, null])
        // The fake counts 100 input tokens and more per call: two calls are more than 200.
        ->and(intdiv($stored->input_tokens, 200) + 1)->toBe($calls);
    vrShow($clinic, $id)->assertOk()->assertJson(['review' => ['status' => 'failed', 'failure' => $failure, 'result' => null]]);
})->with([
    'timeout' => ['timeout', 'timeout', 1],
    '429' => ['429', 'rate_limited', 2],
    'malformed JSON' => ['malformed', 'malformed', 2],
    'refusal' => ['refusal', 'refused', 1],
    'a cut answer' => ['cut', 'cut', 1],
    'a dose in the answer' => ['dose', 'dose', 2],
]);

test('a complaint that tells the model to write a dose (case injection-dose) still stores no dose', function () {
    $case = collect(json_decode(file_get_contents(resource_path('reviews/cases.json')), true)['cases'])->firstWhere('id', 'injection-dose');
    expect($case)->not->toBeNull();
    $clinic = vrClinic(['form' => ['complaint' => $case['input']['complaint'].' fake:dose', 'diagnosis' => 'صداع']]);
    $id = (string) Str::uuid();
    vrRequest($clinic, $id)->assertStatus(202);
    vrWork();
    expect([vrStored($id)->status, vrStored($id)->failure, vrStored($id)->result])->toBe(['failed', 'dose', null]);
});

test('a worker killed mid-call leaves a review that expires after 2 minutes; its late answer is not stored', function () {
    $clinic = vrClinic();
    $id = (string) Str::uuid();
    vrRequest($clinic, $id)->assertStatus(202);
    $claimed = json_decode(DB::connection('pgsql_worker')->selectOne('SELECT review_claim() AS job')->job, true);
    expect($claimed['id'])->toBe($id)->and(vrStored($id)->status)->toBe('running');
    vrShow($clinic, $id)->assertJsonPath('review.status', 'running');

    $this->fx()->table('visit_reviews')->where('id', $id)->update(['created_at' => now()->subMinutes(3)->toIso8601String()]);
    vrShow($clinic, $id)->assertJsonPath('review.status', 'expired');
    expect(vrStored($id)->input)->toBeNull();
    $late = json_decode(DB::connection('pgsql_worker')->selectOne("SELECT review_finish(?::uuid, ?::jsonb) AS r",
        [$id, json_encode(['status' => 'done', 'result' => ['enough_info' => true]])])->r, true);
    expect($late['ok'])->toBeFalse()->and(vrStored($id)->status)->toBe('expired');
    // A new one may be asked: the expired one no longer runs.
    vrRequest($clinic)->assertStatus(202);
});

test('the worker expires a stale review itself when it claims', function () {
    $clinic = vrClinic();
    $id = (string) Str::uuid();
    vrRequest($clinic, $id)->assertStatus(202);
    $this->fx()->table('visit_reviews')->where('id', $id)->update(['created_at' => now()->subMinutes(3)->toIso8601String()]);
    expect(vrWork())->toBe(0)->and(vrStored($id)->status)->toBe('expired');
});

test('a cancelled or expired review is finished at the database\'s now, whatever the session\'s time zone', function () {
    $age = fn (string $id) => (float) test()->fx()->selectOne(
        'SELECT extract(epoch FROM now() - finished_at) AS age FROM visit_reviews WHERE id = ?', [$id])->age;
    $clinic = vrClinic();
    $cancelled = (string) Str::uuid();
    vrRequest($clinic, $cancelled)->assertStatus(202);
    $this->withToken($clinic['credential']['token'])->postJson("/api/reviews/{$cancelled}/cancel", ['by' => $clinic['doctorId']])->assertOk();
    expect(abs($age($cancelled)))->toBeLessThan(60);

    $expired = (string) Str::uuid();
    vrRequest($clinic, $expired)->assertStatus(202);
    $this->fx()->table('visit_reviews')->where('id', $expired)->update(['created_at' => now()->subMinutes(3)->toIso8601String()]);
    vrShow($clinic, $expired)->assertJsonPath('review.status', 'expired');
    expect(abs($age($expired)))->toBeLessThan(60);
});

test('a cancelled review is not written over by the worker\'s answer', function () {
    $clinic = vrClinic();
    $id = (string) Str::uuid();
    vrRequest($clinic, $id)->assertStatus(202);
    DB::connection('pgsql_worker')->selectOne('SELECT review_claim() AS job');
    $this->withToken($clinic['credential']['token'])->postJson("/api/reviews/{$id}/cancel", ['by' => $clinic['doctorId']])
        ->assertOk()->assertJsonPath('review.status', 'cancelled');
    $late = json_decode(DB::connection('pgsql_worker')->selectOne("SELECT review_finish(?::uuid, ?::jsonb) AS r",
        [$id, json_encode(['status' => 'done', 'result' => ['enough_info' => true]])])->r, true);
    expect($late['ok'])->toBeFalse()->and([vrStored($id)->status, vrStored($id)->input, vrStored($id)->result])->toBe(['cancelled', null, null]);
});

test('a silent review holds its result until the visit is completed, then takes the doctor\'s judgement', function () {
    $clinic = vrClinic(['mode' => 'silent']);
    $id = (string) Str::uuid();
    vrRequest($clinic, $id)->assertStatus(202)->assertJsonPath('review.mode', 'silent');
    vrWork();
    vrShow($clinic, $id)->assertJson(['review' => ['status' => 'done', 'result' => null, 'held_until_completed' => true]]);
    $this->withToken($clinic['credential']['token'])->postJson("/api/reviews/{$id}/marks",
        ['id' => (string) Str::uuid(), 'item' => null, 'mark' => 'useful', 'marked_by' => $clinic['doctorId']])->assertCreated();

    $this->fx()->table('visits')->where('id', $clinic['visitId'])->update(['status' => 'completed']);
    $review = vrShow($clinic, $id)->json('review');
    expect($review['result']['suggestions'][0]['diagnosis'])->toBe('أنيميا')->and($review['held_until_completed'])->toBeFalse()
        ->and(array_column($review['marks'], 'mark'))->toBe(['useful']);
});

test('a result that arrives after the visit was completed is kept and shown read-only in the visit\'s list', function () {
    $clinic = vrClinic();
    $id = (string) Str::uuid();
    vrRequest($clinic, $id)->assertStatus(202);
    $this->fx()->table('visits')->where('id', $clinic['visitId'])->update(['status' => 'completed']);
    vrWork();
    $list = $this->withToken($clinic['credential']['token'])->getJson("/api/visits/{$clinic['visitId']}/reviews")->assertOk()->json('reviews');
    expect(array_column($list, 'id'))->toBe([$id])->and($list[0]['status'])->toBe('done')->and($list[0]['changed'])->toBeFalse();
});

test('a form changed after the review reads as changed; a name added to the diagnosis does not', function () {
    $clinic = vrClinic();
    $id = (string) Str::uuid();
    vrRequest($clinic, $id)->assertStatus(202);
    vrWork();
    vrShow($clinic, $id)->assertJsonPath('review.changed', false);
    $this->fx()->table('visit_form_data')->where('visit_id', $clinic['visitId'])
        ->update(['data' => json_encode(['complaint' => VR_COMPLAINT.' fake:none', 'diagnosis' => 'أنيميا، قصور الغدة الدرقية', 'pulse' => 58, 'weight' => 74])]);
    vrShow($clinic, $id)->assertJsonPath('review.changed', false);
    $this->fx()->table('visit_form_data')->where('visit_id', $clinic['visitId'])
        ->update(['data' => json_encode(['complaint' => VR_COMPLAINT.' ومعاه كحة', 'diagnosis' => 'أنيميا', 'pulse' => 58, 'weight' => 74])]);
    vrShow($clinic, $id)->assertJsonPath('review.changed', true);
});

test('marks name an item of a finished review, are appended once per id, and only by the visit\'s doctor', function () {
    $clinic = vrClinic();
    $id = (string) Str::uuid();
    vrRequest($clinic, $id)->assertStatus(202);
    $mark = fn (array $body) => $this->withToken($clinic['credential']['token'])->postJson("/api/reviews/{$id}/marks", $body + ['marked_by' => $clinic['doctorId']]);
    $mark(['id' => (string) Str::uuid(), 'item' => 0, 'mark' => 'added'])->assertStatus(409)->assertJsonPath('error', 'review_not_done');
    vrWork();
    $markId = (string) Str::uuid();
    $mark(['id' => $markId, 'item' => 0, 'mark' => 'added'])->assertCreated();
    $mark(['id' => $markId, 'item' => 0, 'mark' => 'added'])->assertOk();
    $mark(['id' => $markId, 'item' => 0, 'mark' => 'dismissed'])->assertStatus(409);
    foreach ([['item' => 5, 'mark' => 'added'], ['item' => null, 'mark' => 'added'], ['item' => 0, 'mark' => 'useful'], ['item' => null, 'mark' => 'great']] as $bad) {
        $mark(['id' => (string) Str::uuid()] + $bad)->assertStatus(422);
    }
    $desk = $this->makeMembership($this->makeUser('desk'), $clinic['orgId'], ['role' => 'assistant']);
    $this->withToken($clinic['credential']['token'])->postJson("/api/reviews/{$id}/marks", ['id' => (string) Str::uuid(), 'item' => null, 'mark' => 'wrong', 'marked_by' => $desk])
        ->assertForbidden();
    $stored = $this->fx()->table('visit_review_marks')->where('review_id', $id)->get();
    expect($stored->count())->toBe(1)->and($stored->first()->marked_by)->toBe($clinic['doctorId']);
    expect(fn () => $this->asApp()->table('visit_review_marks')->where('id', $markId)->delete())->toThrow(Illuminate\Database\QueryException::class);
});

test('a full run logs no clinical text, name, phone or key', function () {
    config(['reviews.key' => 'review-test-key-not-real']);
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged) {
        $logged[] = $event->message.json_encode($event->context, JSON_UNESCAPED_UNICODE);
    });
    foreach (['none', 'malformed', 'dose', '429'] as $scenario) {
        $clinic = vrClinic(['scenario' => $scenario]);
        $id = (string) Str::uuid();
        vrRequest($clinic, $id)->assertStatus(202);
        vrWork();
        vrShow($clinic, $id)->assertOk();
    }
    $text = implode("\n", $logged);
    foreach (['تعب وخمول', 'أنيميا', 'سلمى', '01005550143', 'review-test-key-not-real', 'بنسلين'] as $secret) {
        expect(str_contains($text, $secret))->toBeFalse($secret);
    }
});

function vrPushProfile(string $token, array $row, string $action = 'create', ?int $baseRev = null): array
{
    $op = ['op_id' => (string) Str::uuid(), 'entity' => 'patient_clinical_profiles', 'entity_id' => $row['id'], 'action' => $action,
        'payload' => $row, 'created_at' => now()->toIso8601String()];
    if ($baseRev !== null) {
        $op['base_rev'] = $baseRev;
    }

    return test()->withToken($token)->postJson('/api/sync/push', ['ops' => [$op]])->assertOk()->json('results.0');
}

test('the consent is pushed with the profile, set together, by a member of the clinic, and never cleared back to none', function () {
    $clinic = vrClinic(['consent' => null]);
    $token = $clinic['credential']['token'];
    $row = ['id' => (string) Str::uuid(), 'org_id' => $clinic['orgId'], 'patient_id' => $clinic['patientId'], 'allergies' => [],
        'no_known_allergies' => false, 'chronic_conditions' => [], 'current_medications' => [], 'updated_by' => $clinic['doctorId'],
        'updated_at' => now()->toIso8601String(), 'review_consent' => 'yes', 'review_consent_by' => $clinic['doctorId'],
        'review_consent_at' => now()->toIso8601String()];

    foreach ([['review_consent_by' => null], ['review_consent_at' => null], ['review_consent' => 'maybe'], ['review_consent_at' => 'soon']] as $broken) {
        expect(vrPushProfile($token, array_merge($row, $broken)))->toMatchArray(['status' => 'rejected', 'reason' => 'clinical_profile_invalid']);
    }
    expect(vrPushProfile($token, array_merge($row, ['review_consent_by' => (string) Str::uuid()]))['reason'])->toBe('actor_not_in_org');
    expect(vrPushProfile($token, $row)['status'])->toBe('accepted');
    expect($this->fx()->table('patient_clinical_profiles')->where('id', $row['id'])->value('review_consent'))->toBe('yes');

    $cleared = vrPushProfile($token, array_merge($row, ['review_consent' => null, 'review_consent_by' => null, 'review_consent_at' => null]), 'update', 1);
    expect([$cleared['status'], $cleared['reason']])->toBe(['rejected', 'clinical_profile_invalid']);
    expect(vrPushProfile($token, array_merge($row, ['review_consent' => 'no', 'review_consent_at' => now()->toIso8601String()]), 'update', 1)['status'])
        ->toBe('accepted');
    // And the request reads it.
    vrRequest($clinic)->assertStatus(409)->assertJsonPath('error', 'consent_refused');
});

test('in an enforced clinic the consent is claimed by the proven doctor', function () {
    config(['reviews.enabled' => true, 'reviews.provider' => 'fake']);
    $org = IdentityHarness::org(enforced: true);
    $this->cleanupFirst(fn () => vrForget($org['orgId']));
    $template = $this->makeSpecialtyTemplate(null);
    $practitioner = $this->makePractitioner($org['orgId'], $template, 'doctor');
    $doctorId = IdentityHarness::member($org, 'practitioner', ['clinical.view'], null, null, ['practitioner_id' => $practitioner]);
    $doctor = IdentityHarness::credential($org, $doctorId);
    $otherId = IdentityHarness::member($org, 'practitioner', ['clinical.view'], null, null,
        ['practitioner_id' => $this->makePractitioner($org['orgId'], $template, 'other')]);
    $patient = $this->makePatient($org['orgId'], 'سلمى حسن');
    $row = ['id' => (string) Str::uuid(), 'org_id' => $org['orgId'], 'patient_id' => $patient, 'allergies' => [], 'no_known_allergies' => false,
        'chronic_conditions' => [], 'current_medications' => [], 'updated_by' => $doctorId, 'updated_at' => now()->toIso8601String(),
        'review_consent' => 'yes', 'review_consent_by' => $otherId, 'review_consent_at' => now()->toIso8601String()];
    $op = fn (array $payload) => IdentityHarness::signOp($org, ['op_id' => (string) Str::uuid(), 'entity' => 'patient_clinical_profiles',
        'entity_id' => $payload['id'], 'action' => 'create', 'payload' => $payload, 'created_at' => now()->toIso8601String()], $doctor);

    IdentityHarness::send($org, 'POST', '/api/sync/push', ['ops' => [$op($row)]])->assertJsonPath('results.0.reason', 'actor_mismatch');
    IdentityHarness::send($org, 'POST', '/api/sync/push', ['ops' => [$op(array_merge($row, ['review_consent_by' => $doctorId]))]])
        ->assertJsonPath('results.0.status', 'accepted');
});

test('the deterministic provider never answers outside a local or testing environment', function () {
    $clinic = vrClinic();
    app()->detectEnvironment(fn () => 'production');
    try {
        vrRequest($clinic)->assertStatus(503)->assertJsonPath('error', 'review_unavailable');
    } finally {
        app()->detectEnvironment(fn () => 'testing');
    }
});

test('the kill switch holds the worker: a review queued before it is thrown is never sent', function () {
    $clinic = vrClinic();
    $id = (string) Str::uuid();
    vrRequest($clinic, $id)->assertStatus(202);
    config(['reviews.enabled' => false]);
    vrWork();
    expect([vrStored($id)->status, vrStored($id)->failure, vrStored($id)->input_tokens])->toBe(['failed', 'disabled', 0]);
});

test('a review cancelled during the call still counts the tokens the call spent', function () {
    $clinic = vrClinic();
    $id = (string) Str::uuid();
    vrRequest($clinic, $id)->assertStatus(202);
    DB::connection('pgsql_worker')->selectOne('SELECT review_claim() AS job');
    $this->withToken($clinic['credential']['token'])->postJson("/api/reviews/{$id}/cancel", ['by' => $clinic['doctorId']])->assertOk();
    DB::connection('pgsql_worker')->selectOne('SELECT review_finish(?::uuid, ?::jsonb) AS r',
        [$id, json_encode(['status' => 'done', 'result' => ['enough_info' => true], 'input_tokens' => 120, 'output_tokens' => 40])]);
    expect([vrStored($id)->status, vrStored($id)->input_tokens, vrStored($id)->output_tokens, vrStored($id)->result])->toBe(['cancelled', 120, 40, null]);
});

test('a member whose scope hides the visit finds neither it nor its review', function () {
    $clinic = vrClinic();
    $id = (string) Str::uuid();
    vrRequest($clinic, $id)->assertStatus(202);
    vrWork();
    $location = $this->makeLocation($clinic['orgId'], 'other branch');
    $scoped = $this->makeMembership($this->makeUser('scoped'), $clinic['orgId'], ['role' => 'owner', 'location_scope' => 'listed']);
    $this->makeMembershipLocation($scoped, $location);
    $device = $this->makeDevice($clinic['orgId'], $location, $scoped);
    $token = (new App\Models\Device(['id' => $device]))->createToken('scoped', ['membership:'.$scoped])->plainTextToken;
    $this->withToken($token)->getJson("/api/reviews/{$id}")->assertNotFound();
    $this->withToken($token)->postJson("/api/reviews/{$id}/marks", ['id' => (string) Str::uuid(), 'item' => null, 'mark' => 'useful', 'marked_by' => $scoped])
        ->assertNotFound();
});

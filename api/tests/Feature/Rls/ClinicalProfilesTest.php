<?php

use Illuminate\Support\Str;
use Tests\Support\IdentityHarness;

/**
 * The clinical profile and the general form's new keys (docs/design-phase-2-4.md,
 * P5; docs/schema.md's v34 additions):
 * 2026_09_12_000093_add_clinical_profiles_and_visit_fields.php and
 * SyncOpApplier's clinical profile and form text rules.
 */

/** @return array{credential: array, patientId: string} */
function profileFixture(?array $credential = null): array
{
    $test = test();
    $credential ??= makeAuthenticatedDevice();
    $orgId = $credential['orgId'];
    $test->cleanupFirst(fn () => forgetProfiles($orgId));

    return ['credential' => $credential, 'patientId' => $test->makePatient($orgId, 'سلمى حسن')];
}

function forgetProfiles(string $orgId): void
{
    $fx = test()->fx();
    $fx->table('audit_log')->where('org_id', $orgId)->where('entity', 'patient_clinical_profiles')->delete();
    $fx->table('sync_ledger')->where('org_id', $orgId)->where('entity', 'patient_clinical_profiles')->delete();
    $fx->table('patient_clinical_profiles')->where('org_id', $orgId)->delete();
}

function profileRow(array $fixture, array $overrides = []): array
{
    return array_merge([
        'id' => (string) Str::uuid(),
        'org_id' => $fixture['credential']['orgId'],
        'patient_id' => $fixture['patientId'],
        'allergies' => ['بنسلين'],
        'no_known_allergies' => false,
        'chronic_conditions' => ['ضغط'],
        'current_medications' => [['name' => 'Amlodipine 5mg', 'dose' => 'قرص مرة يوميًا']],
        'updated_by' => $fixture['credential']['membershipId'],
        'updated_at' => now()->toIso8601String(),
    ], $overrides);
}

function profileOp(array $row, string $action = 'create', int $baseRev = 1): array
{
    return withBaseRev([
        'op_id' => (string) Str::uuid(), 'entity' => 'patient_clinical_profiles', 'entity_id' => $row['id'], 'action' => $action,
        'payload' => $action === 'delete' ? null : $row, 'created_at' => now()->toIso8601String(),
    ], ['base_rev' => $baseRev]);
}

function storedProfile(string $id): ?array
{
    $row = test()->fx()->table('patient_clinical_profiles')->where('id', $id)->first();

    return $row === null ? null : (array) $row;
}

// --- Structure ---------------------------------------------------------------

test('patient_clinical_profiles is forced under RLS by organization, keys bound, one per patient, no DELETE grant', function () {
    $flags = $this->fx()->selectOne("SELECT relrowsecurity, relforcerowsecurity FROM pg_class WHERE relname = 'patient_clinical_profiles'");
    expect([$flags->relrowsecurity, $flags->relforcerowsecurity])->toBe([true, true]);

    $grants = collect($this->asOwner()->select(
        "SELECT privilege_type FROM information_schema.role_table_grants
         WHERE table_name = 'patient_clinical_profiles' AND grantee = 'clintra_app' ORDER BY privilege_type"
    ))->pluck('privilege_type')->all();
    expect($grants)->toBe(['INSERT', 'SELECT']);

    $policy = $this->fx()->selectOne("SELECT qual, with_check FROM pg_policies WHERE tablename = 'patient_clinical_profiles'");
    expect([$policy->qual, $policy->with_check])->toBe(['(org_id = current_org())', '(org_id = current_org())']);

    $bound = collect($this->fx()->select(<<<'SQL'
        SELECT a.attname FROM pg_constraint k JOIN pg_attribute a ON a.attrelid = k.conrelid AND a.attnum = k.conkey[1]
        WHERE k.conrelid = 'patient_clinical_profiles'::regclass AND k.contype = 'f' AND cardinality(k.conkey) = 2 ORDER BY 1
    SQL))->pluck('attname')->all();
    // P10's consent claimant is bound to the organization too.
    expect($bound)->toBe(['patient_id', 'review_consent_by', 'updated_by']);
});

test('the general form holds exam, investigations and pregnancy, as the contract does', function () {
    $contract = json_decode(file_get_contents(base_path('../contract/reference-data.json')), true)['form_definitions'][0];
    $keys = array_column($contract['schema']['fields'], 'key');
    expect($keys)->toContain('exam', 'investigations', 'pregnancy');
    $stored = json_decode($this->asOwner()->table('form_definitions')->where('id', $contract['id'])->value('schema'), true);
    expect(array_column($stored['fields'], 'key'))->toBe($keys);
});

// --- Accepted writes, and refusals leaving no row ---------------------------------

test('a profile is created and changed; "no known allergies" clears the list; a second profile for the patient is refused', function () {
    $fixture = profileFixture();
    $token = $fixture['credential']['token'];
    $row = profileRow($fixture);

    pushOps($token, [profileOp($row)])->assertOk()->assertJsonPath('results.0.status', 'accepted');
    expect(json_decode(storedProfile($row['id'])['allergies'], true))->toBe(['بنسلين']);

    $none = array_merge($row, ['allergies' => [], 'no_known_allergies' => true]);
    pushOps($token, [profileOp($none, 'update', 1)])->assertOk()->assertJsonPath('results.0.status', 'accepted');
    expect(storedProfile($row['id']))->toMatchArray(['no_known_allergies' => true, 'rev' => 2]);

    $second = profileRow($fixture);
    pushOps($token, [profileOp($second)])->assertOk()
        ->assertJson(['results' => [['status' => 'rejected', 'reason' => 'conflict_patient_has_profile']]]);
    expect(storedProfile($second['id']))->toBeNull();
});

test('an ill-formed profile is refused as clinical_profile_invalid and writes nothing', function (Closure $change) {
    $fixture = profileFixture();
    $row = $change(profileRow($fixture));

    pushOps($fixture['credential']['token'], [profileOp($row)])->assertOk()
        ->assertJson(['results' => [['status' => 'rejected', 'reason' => 'clinical_profile_invalid']]]);
    expect(storedProfile($row['id']))->toBeNull();
    expect($this->fx()->table('sync_ledger')->where('entity_id', $row['id'])->exists())->toBeFalse();
})->with([
    'no known allergies with an allergy' => [fn (array $row) => array_merge($row, ['no_known_allergies' => true])],
    'an empty allergy' => [fn (array $row) => array_merge($row, ['allergies' => ['  ']])],
    'more than 20 allergies' => [fn (array $row) => array_merge($row, ['allergies' => array_fill(0, 21, 'x')])],
    'more than 20 conditions' => [fn (array $row) => array_merge($row, ['chronic_conditions' => array_fill(0, 21, 'x')])],
    'more than 30 medications' => [fn (array $row) => array_merge($row, ['current_medications' => array_fill(0, 31, ['name' => 'x', 'dose' => null])])],
    'a medication with no name' => [fn (array $row) => array_merge($row, ['current_medications' => [['name' => '', 'dose' => 'x']]])],
    'a medication with another key' => [fn (array $row) => array_merge($row, ['current_medications' => [['name' => 'x', 'route' => 'po']]])],
    'a list that is not a list' => [fn (array $row) => array_merge($row, ['allergies' => ['a' => 'بنسلين']])],
    'a text over 200 characters' => [fn (array $row) => array_merge($row, ['chronic_conditions' => [str_repeat('ض', 201)]])],
    'no known allergies not a boolean' => [fn (array $row) => array_merge($row, ['allergies' => [], 'no_known_allergies' => 'yes'])],
]);

test('a profile is never deleted, and its patient never changes', function () {
    $fixture = profileFixture();
    $token = $fixture['credential']['token'];
    $row = profileRow($fixture);
    pushOps($token, [profileOp($row)])->assertOk()->assertJsonPath('results.0.status', 'accepted');

    pushOps($token, [profileOp($row, 'delete', 1)])->assertOk()->assertJsonPath('results.0.reason', 'clinical_profile_immutable');
    $other = $this->makePatient($fixture['credential']['orgId'], 'عمر جمال');
    pushOps($token, [profileOp(array_merge($row, ['patient_id' => $other]), 'update', 1)])->assertOk()
        ->assertJsonPath('results.0.reason', 'column_not_writable');
    expect(storedProfile($row['id']))->toMatchArray(['rev' => 1, 'patient_id' => $fixture['patientId']]);
});

// --- Another clinic; who writes ---------------------------------------------------

test('another clinic can neither write this clinic\'s profile nor read one', function () {
    $fixture = profileFixture();
    $row = profileRow($fixture);
    pushOps($fixture['credential']['token'], [profileOp($row)])->assertOk()->assertJsonPath('results.0.status', 'accepted');

    $other = makeAuthenticatedDevice();
    $this->cleanupFirst(fn () => forgetProfiles($other['orgId']));
    pushOps($other['token'], [profileOp(profileRow($fixture, ['updated_by' => $other['membershipId']]))])->assertOk()
        ->assertJsonPath('results.0.reason', 'org_mismatch');
    // A patient of this clinic with no profile yet: naming the other clinic, the key is bound to the organization.
    $unprofiled = $this->makePatient($fixture['credential']['orgId'], 'منى سامي');
    $borrowed = profileRow($fixture, ['patient_id' => $unprofiled, 'org_id' => $other['orgId'], 'updated_by' => $other['membershipId']]);
    pushOps($other['token'], [profileOp($borrowed)])->assertOk()->assertJsonPath('results.0.status', 'failed');
    expect(storedProfile($borrowed['id']))->toBeNull();
    pushOps($other['token'], [profileOp(array_merge($row, ['org_id' => $other['orgId'], 'allergies' => [], 'updated_by' => $other['membershipId']]), 'update', 1)])
        ->assertOk()->assertJsonPath('results.0.reason', 'conflict_stale_rev');
    expect(json_decode(storedProfile($row['id'])['allergies'], true))->toBe(['بنسلين']);

    $pulled = collect($this->withToken($other['token'])->getJson('/api/sync/pull?cursor=0')->assertOk()->json('rows'));
    expect($pulled->where('entity', 'patient_clinical_profiles')->all())->toBe([]);
});

test('in an enforced clinic a practitioner writes a profile and the front desk does not', function (string $role) {
    $org = IdentityHarness::org(enforced: true);
    $this->cleanupFirst(fn () => forgetProfiles($org['orgId']));
    $practitioner = $this->makePractitioner($org['orgId'], $this->makeSpecialtyTemplate(null));
    $patient = $this->makePatient($org['orgId']);
    $doctor = IdentityHarness::member($org, 'practitioner', [], overrides: ['practitioner_id' => $practitioner]);
    $desk = IdentityHarness::member($org, $role, []);
    $credentials = [$doctor => IdentityHarness::credential($org, $doctor), $desk => IdentityHarness::credential($org, $desk)];
    $send = function (string $membership, array $row) use ($org, $credentials) {
        $op = ['op_id' => (string) Str::uuid(), 'entity' => 'patient_clinical_profiles', 'entity_id' => $row['id'], 'action' => 'create',
            'payload' => $row, 'created_at' => now()->toIso8601String()];

        return IdentityHarness::send($org, 'POST', '/api/sync/push', ['ops' => [IdentityHarness::signOp($org, $op, $credentials[$membership])]])->assertOk();
    };
    $fixture = ['credential' => ['orgId' => $org['orgId'], 'membershipId' => $desk], 'patientId' => $patient];

    $refused = profileRow($fixture, ['updated_by' => $desk]);
    $send($desk, $refused)->assertJsonPath('results.0.reason', 'permission_denied');
    expect(storedProfile($refused['id']))->toBeNull();
    $send($doctor, profileRow($fixture, ['updated_by' => $doctor]))->assertJsonPath('results.0.status', 'accepted');
})->with(['assistant', 'manager']);

test('in an unenforced clinic the server leaves who writes a profile to the device', function () {
    $credential = makeAuthenticatedDevice(['role' => 'assistant']);
    $fixture = profileFixture($credential);

    pushOps($credential['token'], [profileOp(profileRow($fixture))])->assertOk()->assertJsonPath('results.0.status', 'accepted');
});

// --- The visit form's new keys --------------------------------------------------

test('the form takes exam, investigations and an answer to pregnancy, and refuses another answer', function () {
    $fixture = prescriptionFixture();
    $credential = $fixture['credential'];
    $definition = $this->asOwner()->table('form_definitions')->where('is_current', true)->value('id');
    $form = fn (array $data) => [
        'op_id' => (string) Str::uuid(), 'entity' => 'visit_form_data', 'entity_id' => (string) Str::uuid(), 'action' => 'create',
        'payload' => ['visit_id' => $fixture['visitId'], 'form_definition_id' => $definition, 'data' => $data], 'created_at' => now()->toIso8601String(),
    ];
    $this->cleanupFirst(function () use ($fixture, $credential) {
        $this->fx()->table('audit_log')->where('org_id', $credential['orgId'])->delete();
        $this->fx()->table('sync_ledger')->where('org_id', $credential['orgId'])->delete();
        $this->fx()->table('visit_form_data')->where('visit_id', $fixture['visitId'])->delete();
    });

    pushOps($credential['token'], [$form(['complaint' => 'تعب', 'pregnancy' => 'maybe'])])->assertOk()
        ->assertJsonPath('results.0.reason', 'invalid_form_value');
    pushOps($credential['token'], [$form(['exam' => ['x'], 'pregnancy' => 'no'])])->assertOk()
        ->assertJsonPath('results.0.reason', 'invalid_form_value');
    pushOps($credential['token'], [$form(['complaint' => 'تعب', 'exam' => 'شحوب', 'investigations' => 'Hb 9', 'pregnancy' => 'unknown'])])
        ->assertOk()->assertJsonPath('results.0.status', 'accepted');
});

test('in an enforced clinic the front desk may write vitals with the new keys empty, and nothing in them', function () {
    $org = IdentityHarness::org(enforced: true);
    $practitioner = $this->makePractitioner($org['orgId'], $this->makeSpecialtyTemplate(null));
    $patient = $this->makePatient($org['orgId']);
    $visit = $this->makeVisit($org['orgId'], $org['locationId'], $practitioner, $patient, $org['ownerId'], ['status' => 'arrived']);
    $desk = IdentityHarness::member($org, 'assistant', []);
    $credential = IdentityHarness::credential($org, $desk);
    $definition = $this->asOwner()->table('form_definitions')->where('is_current', true)->value('id');
    $send = function (array $data) use ($org, $credential, $visit, $definition) {
        $op = ['op_id' => (string) Str::uuid(), 'entity' => 'visit_form_data', 'entity_id' => (string) Str::uuid(), 'action' => 'create',
            'payload' => ['visit_id' => $visit, 'form_definition_id' => $definition, 'data' => $data], 'created_at' => now()->toIso8601String()];

        return IdentityHarness::send($org, 'POST', '/api/sync/push', ['ops' => [IdentityHarness::signOp($org, $op, $credential)]])->assertOk();
    };

    $send(['weight' => 74, 'exam' => 'شحوب'])->assertJsonPath('results.0.reason', 'permission_denied');
    $send(['weight' => 74, 'pregnancy' => 'no'])->assertJsonPath('results.0.reason', 'permission_denied');
    $send(['weight' => 74, 'complaint' => '', 'exam' => '', 'investigations' => null, 'pregnancy' => null, 'diagnosis' => ''])
        ->assertJsonPath('results.0.status', 'accepted');
});

// --- The bootstrap ------------------------------------------------------------------

test('the bootstrap sends the profiles of the window\'s patients, never another clinic\'s', function () {
    $fixture = profileFixture();
    $credential = $fixture['credential'];
    $practitioner = $this->makePractitioner($credential['orgId'], $this->makeSpecialtyTemplate(null));
    $this->makeVisit($credential['orgId'], $credential['locationId'], $practitioner, $fixture['patientId'], $credential['membershipId'],
        ['visit_date' => now()->toDateString()]);
    $row = profileRow($fixture);
    $insert = fn (array $profile) => $this->fx()->table('patient_clinical_profiles')->insert(array_merge($profile, [
        'allergies' => json_encode($profile['allergies']), 'chronic_conditions' => json_encode($profile['chronic_conditions']),
        'current_medications' => json_encode($profile['current_medications']), 'rev' => 1,
    ]));
    $insert($row);
    $unseen = profileFixture($credential);
    $insert(profileRow($unseen));
    $foreign = profileFixture(makeAuthenticatedDevice());
    $insert(profileRow($foreign));

    $sent = collect(drainBootstrap($credential['token']))->where('entity', 'patient_clinical_profiles');
    expect($sent->pluck('entity_id')->all())->toBe([$row['id']]);
    expect($sent->first()['payload']['current_medications'])->toEqual($row['current_medications']);
    bootstrapPull($credential['token'], '14:')->assertOk();
    bootstrapPull($credential['token'], '18:')->assertStatus(422);
});

<?php

use Illuminate\Support\Str;
use Tests\Support\IdentityHarness;

/**
 * A visit's specialty form row (docs/design-phase-2-4.md, P6): the second
 * visit_form_data row, for the practitioner's specialty form, checked
 * against its definition (SyncOpApplier::specialtyFormRefusal, the shared
 * validator App\Support\Forms\FormSchema), and corrected after completion
 * through the same revisions as the general row.
 */
const PHYSIO_TEMPLATE = '99e85dc7-a862-4eda-b886-db9f636bf155';
const PHYSIO_DEFINITION = '14395ac2-5c12-473c-b090-8b88c6092fc2';
const DENTAL_TEMPLATE = '67733c85-fad8-4cde-8a6a-97c5a05464b1';

/** @return array<string, mixed> */
function specialtyFixture(string $templateId = PHYSIO_TEMPLATE, string $status = 'in_room'): array
{
    $test = test();
    $credential = makeAuthenticatedDevice();
    $orgId = $credential['orgId'];
    $practitionerId = $test->makePractitioner($orgId, $templateId, 'أخصائي');
    $visitId = $test->makeVisit($orgId, $credential['locationId'], $practitionerId, $test->makePatient($orgId), $credential['membershipId'], ['status' => $status]);
    $test->cleanupFirst(function () use ($orgId, $visitId) {
        $fx = test()->fx();
        $fx->table('audit_log')->where('org_id', $orgId)->delete();
        $fx->table('sync_ledger')->where('org_id', $orgId)->delete();
        $fx->table('visit_form_revisions')->where('org_id', $orgId)->delete();
        $fx->table('visit_form_data')->where('visit_id', $visitId)->delete();
    });

    return ['credential' => $credential, 'orgId' => $orgId, 'practitionerId' => $practitionerId, 'visitId' => $visitId];
}

function specialtyOp(array $fixture, string $action, array $data, ?string $formId = null, array $extra = []): array
{
    $formId ??= (string) Str::uuid();

    return array_merge([
        'op_id' => (string) Str::uuid(),
        'entity' => 'visit_form_data',
        'entity_id' => $formId,
        'action' => $action,
        'payload' => ['id' => $formId, 'visit_id' => $fixture['visitId'], 'form_definition_id' => PHYSIO_DEFINITION, 'data' => $data],
        'created_at' => now()->toIso8601String(),
    ], $action === 'create' ? [] : ['base_rev' => 1], $extra);
}

function pushSpecialty(array $fixture, array $ops): array
{
    return test()->withToken($fixture['credential']['token'])->postJson('/api/sync/push', ['ops' => $ops])->assertOk()->json('results');
}

test('the practitioner\'s form row is written beside the general one when its data fits the definition', function () {
    $fixture = specialtyFixture();
    $data = ['pain' => 4, 'range_of_motion' => [['label' => 'ثني الركبة', 'side' => 'right', 'value' => 110]], 'done' => ['تمارين تقوية']];
    $create = specialtyOp($fixture, 'create', $data);

    expect(pushSpecialty($fixture, [$create])[0]['status'])->toBe('accepted');
    $stored = $this->fx()->table('visit_form_data')->where('id', $create['entity_id'])->first();
    expect(json_decode($stored->data, true))->toEqual($data);
    expect($stored->form_definition_id)->toBe(PHYSIO_DEFINITION);
});

test('data that does not fit the definition is invalid_form_value, on a create and on an update', function () {
    $fixture = specialtyFixture();
    $create = specialtyOp($fixture, 'create', ['pain' => 4]);
    pushSpecialty($fixture, [$create]);

    foreach ([['pain' => 11], ['done' => ['رقص']], ['unknown' => 1], ['range_of_motion' => [['label' => 'ثني', 'value' => 400]]]] as $data) {
        $update = specialtyOp($fixture, 'update', $data, $create['entity_id']);
        $result = pushSpecialty($fixture, [$update])[0];
        expect([$result['status'], $result['reason']])->toBe(['rejected', 'invalid_form_value']);
    }
    $refused = specialtyOp($fixture, 'create', ['pain' => -1]);
    expect(pushSpecialty($fixture, [$refused])[0]['reason'])->toBe('invalid_form_value');
    expect(json_decode($this->fx()->table('visit_form_data')->where('id', $create['entity_id'])->value('data'), true))->toBe(['pain' => 4]);
    expect($this->fx()->table('visit_form_data')->where('id', $refused['entity_id'])->exists())->toBeFalse();
});

test('a new row of a form that is not the visit\'s practitioner\'s is form_not_for_visit', function () {
    $fixture = specialtyFixture(DENTAL_TEMPLATE);
    $create = specialtyOp($fixture, 'create', ['pain' => 4]);

    $result = pushSpecialty($fixture, [$create])[0];

    expect([$result['status'], $result['reason']])->toBe(['rejected', 'form_not_for_visit']);
    expect($this->fx()->table('visit_form_data')->where('visit_id', $fixture['visitId'])->exists())->toBeFalse();
});

test('a completed visit\'s form row is changed only by a correction, which is held to the definition too', function () {
    $fixture = specialtyFixture();
    $create = specialtyOp($fixture, 'create', ['pain' => 6]);
    pushSpecialty($fixture, [$create]);
    $this->fx()->table('visits')->where('id', $fixture['visitId'])->update(['status' => 'completed']);

    $direct = specialtyOp($fixture, 'update', ['pain' => 5], $create['entity_id']);
    expect(pushSpecialty($fixture, [$direct])[0]['status'])->not->toBe('accepted');

    $correction = function (array $newData) use ($fixture, $create) {
        $groupId = (string) Str::uuid();
        $revisionId = (string) Str::uuid();
        $now = now()->toIso8601String();

        return [
            ['op_id' => (string) Str::uuid(), 'entity' => 'visit_form_revisions', 'entity_id' => $revisionId, 'action' => 'create',
                'payload' => ['id' => $revisionId, 'org_id' => $fixture['orgId'], 'visit_id' => $fixture['visitId'],
                    'visit_form_data_id' => $create['entity_id'], 'revision_no' => 1, 'replaced_rev' => 1,
                    'previous_data' => ['pain' => 6], 'new_data' => $newData, 'reason' => 'اتكتب غلط',
                    'corrected_by' => $fixture['credential']['membershipId'], 'corrected_at' => $now,
                    'device_id' => $fixture['credential']['deviceId']],
                'created_at' => $now, 'group_id' => $groupId],
            specialtyOp($fixture, 'update', $newData, $create['entity_id'], ['group_id' => $groupId]),
        ];
    };

    $refused = pushSpecialty($fixture, $correction(['pain' => 12]));
    expect(collect($refused)->pluck('status')->unique()->all())->not->toContain('accepted');
    expect(collect($refused)->pluck('reason')->all())->toContain('invalid_form_value');

    $accepted = pushSpecialty($fixture, $correction(['pain' => 5]));
    expect(collect($accepted)->pluck('status')->unique()->all())->toBe(['accepted']);
    expect(json_decode($this->fx()->table('visit_form_data')->where('id', $create['entity_id'])->value('data'), true))->toBe(['pain' => 5]);
    expect($this->fx()->table('visit_form_revisions')->where('visit_form_data_id', $create['entity_id'])->count())->toBe(1);
});

test('another clinic cannot write a specialty row onto this clinic\'s visit', function () {
    $fixture = specialtyFixture();
    $other = makeAuthenticatedDevice();
    $create = specialtyOp($fixture, 'create', ['pain' => 4]);

    $result = $this->withToken($other['token'])->postJson('/api/sync/push', ['ops' => [$create]])->assertOk()->json('results.0');

    expect($result['status'])->not->toBe('accepted');
    expect($this->fx()->table('visit_form_data')->where('id', $create['entity_id'])->exists())->toBeFalse();
});

test('in an enforced clinic only the visit\'s own practitioner writes its specialty row; the front desk and another doctor are refused', function () {
    $org = IdentityHarness::org(enforced: true);
    $practitioner = $this->makePractitioner($org['orgId'], PHYSIO_TEMPLATE, 'أخصائية');
    $otherPractitioner = $this->makePractitioner($org['orgId'], PHYSIO_TEMPLATE, 'أخصائي تاني');
    $visit = $this->makeVisit($org['orgId'], $org['locationId'], $practitioner, $this->makePatient($org['orgId']), $org['ownerId'], ['status' => 'in_room']);
    $form = (string) Str::uuid();
    $this->cleanupFirst(function () use ($org, $visit) {
        test()->fx()->table('audit_log')->where('org_id', $org['orgId'])->where('entity', 'visit_form_data')->delete();
        test()->fx()->table('sync_ledger')->where('org_id', $org['orgId'])->where('entity', 'visit_form_data')->delete();
        test()->fx()->table('visit_form_data')->where('visit_id', $visit)->delete();
    });
    $mine = IdentityHarness::credential($org, IdentityHarness::member($org, 'practitioner', [], overrides: ['practitioner_id' => $practitioner]));
    $theirs = IdentityHarness::credential($org, IdentityHarness::member($org, 'practitioner', [], overrides: ['practitioner_id' => $otherPractitioner]));
    $desk = IdentityHarness::credential($org, IdentityHarness::member($org, 'assistant', ['clinical.view']));
    $send = function (array $credential, array $data) use ($org, $form, $visit) {
        $op = IdentityHarness::signOp($org, [
            'op_id' => (string) Str::uuid(), 'entity' => 'visit_form_data', 'entity_id' => $form, 'action' => 'create',
            'payload' => ['id' => $form, 'visit_id' => $visit, 'form_definition_id' => PHYSIO_DEFINITION, 'data' => $data],
            'created_at' => now()->toIso8601String(),
        ], $credential);

        return IdentityHarness::send($org, 'POST', '/api/sync/push', ['ops' => [$op]])->assertOk();
    };

    $send($desk, ['pain' => 4])->assertJsonPath('results.0.reason', 'permission_denied');
    $send($theirs, ['pain' => 4])->assertJsonPath('results.0.reason', 'permission_denied');
    $send($mine, ['pain' => 11])->assertJsonPath('results.0.reason', 'invalid_form_value');
    $send($mine, ['pain' => 4])->assertJsonPath('results.0.status', 'accepted');
    expect(json_decode($this->fx()->table('visit_form_data')->where('id', $form)->value('data'), true))->toBe(['pain' => 4]);
});

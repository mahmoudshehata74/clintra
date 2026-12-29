<?php

use Illuminate\Support\Str;

/**
 * A patient's optional sex and birth year (the new-patient form and the
 * profile): SyncOpApplier's patient details rule.
 */
function patientDetailsOp(string $patientId, string $orgId, array $details): array
{
    return [
        'op_id' => (string) Str::uuid(), 'entity' => 'patients', 'entity_id' => $patientId, 'action' => 'update', 'base_rev' => 1,
        'payload' => ['id' => $patientId, 'org_id' => $orgId, 'full_name' => 'patient',
            'created_at' => test()->fx()->table('patients')->where('id', $patientId)->value('created_at')] + $details,
        'created_at' => now()->toIso8601String(),
    ];
}

test('a sex is male or female and a birth year 1900 to this year; anything else is refused and writes nothing', function (array $details, ?string $reason) {
    $credential = makeAuthenticatedDevice();
    $patientId = $this->makePatient($credential['orgId']);
    $op = patientDetailsOp($patientId, $credential['orgId'], $details);
    $this->cleanupFirst(fn () => forgetPatientOps([$op['op_id']], $patientId));

    $result = pushOps($credential['token'], [$op])->assertOk()->json('results.0');

    if ($reason === null) {
        expect($result['status'])->toBe('accepted');
        expect((array) $this->fx()->table('patients')->where('id', $patientId)->first(['gender', 'birth_year']))->toBe($details + ['gender' => null, 'birth_year' => null]);
    } else {
        expect($result)->toMatchArray(['status' => 'rejected', 'reason' => $reason]);
        expect($this->fx()->table('patients')->where('id', $patientId)->value('rev'))->toBe(1);
    }
})->with([
    'female, 1987' => [['gender' => 'female', 'birth_year' => 1987], null],
    'male' => [['gender' => 'male'], null],
    'unknown again' => [['gender' => null, 'birth_year' => null], null],
    'another sex' => [['gender' => 'other'], 'patient_invalid'],
    'before 1900' => [['birth_year' => 1899], 'patient_invalid'],
    'next year' => [['birth_year' => (int) now('Africa/Cairo')->format('Y') + 1], 'patient_invalid'],
    'a string' => [['birth_year' => '1987'], 'patient_invalid'],
]);

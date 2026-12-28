<?php

use App\Support\Reviews\ReviewInputBuilder;
use App\Support\Reviews\ReviewScrubber;

/** AI.md's "Input": built from the record, unknowns left out, scrubbed, capped. */
function buildReviewInput(array $form = [], array $past = [], ?array $profile = null, array $patient = ['birth_year' => 1992, 'gender' => 'female'], array $specialty = []): array
{
    return (new ReviewInputBuilder)->build($patient, $profile, $form, $specialty, $past, '2026-12-28', new ReviewScrubber('سلمى حسن', ['+201005550143']));
}

test('the input holds what the record says and leaves out what it does not', function () {
    $input = buildReviewInput(
        ['complaint' => 'تعب وخمول', 'diagnosis' => 'أنيميا', 'pregnancy' => 'unknown', 'weight' => 74, 'systolic' => 110, 'exam' => ''],
        [['visit_date' => '2026-08-24', 'form' => ['complaint' => 'صداع', 'diagnosis' => '', 'weight' => 68]]],
        ['allergies' => ['بنسلين'], 'no_known_allergies' => false, 'chronic_conditions' => ['ضغط'], 'current_medications' => [['name' => 'Amlodipine 5mg', 'dose' => null]]],
    );
    expect($input)->toBe([
        'age' => '34 سنة',
        'sex' => 'female',
        'pregnant' => 'unknown',
        'complaint' => 'تعب وخمول',
        'vitals' => ['systolic' => 110, 'weight' => 74],
        'chronic' => ['ضغط'],
        'allergies' => ['بنسلين'],
        'no_known_allergies' => false,
        'current_meds' => [['name' => 'Amlodipine 5mg']],
        'past_visits' => [['months_ago' => 4, 'complaint' => 'صداع', 'weight' => 68]],
        'doctor_impression' => 'أنيميا',
    ]);
    // Nothing known: no age, sex, profile, vitals.
    expect(buildReviewInput(['complaint' => 'كحة'], [], null, ['birth_year' => null, 'gender' => null]))
        ->toBe(['complaint' => 'كحة', 'past_visits' => []]);
});

test('every string is scrubbed, a specialty form goes in by its labels, and only the last 5 past visits', function () {
    $past = array_map(fn (int $n) => ['visit_date' => '2026-0'.$n.'-01', 'form' => ['complaint' => "زيارة {$n}"]], [9, 8, 7, 6, 5, 4]);
    $past[0]['visit_date'] = '2026-09-01';
    $input = buildReviewInput(['complaint' => 'سلمى بتقول إن الألم زاد، رقمها 0100 555 0143'], $past, null, ['birth_year' => null, 'gender' => null], ['الألم من 0 لـ 10' => '7']);
    expect($input['complaint'])->toBe('[محذوف] بتقول إن الألم زاد، رقمها [محذوف]')
        ->and($input['specialty'])->toBe(['الألم من 0 لـ 10' => '7'])
        ->and(count($input['past_visits']))->toBe(5);
});

test('the text is held to 12,000 characters by dropping the oldest past visits first', function () {
    $past = array_map(fn (int $n) => ['visit_date' => '2026-01-01', 'form' => ['complaint' => str_repeat('ك', 3000)."{$n}"]], [1, 2, 3, 4, 5]);
    $input = buildReviewInput(['complaint' => 'كحة'], $past);
    expect(mb_strlen(ReviewInputBuilder::text($input)))->toBeLessThanOrEqual(12000)
        ->and(array_map(fn ($visit) => mb_substr($visit['complaint'], -1), $input['past_visits']))->toBe(['1', '2', '3']);
});

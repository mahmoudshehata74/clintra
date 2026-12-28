<?php

use App\Support\Reviews\ReviewResultChecker;
use App\Support\Reviews\ReviewScrubber;

/** AI.md's "Output": what an answer must be before it is stored. */
function reviewAnswer(array $overrides = []): array
{
    return array_merge([
        'enough_info' => true,
        'red_flags' => [],
        'suggestions' => [
            ['diagnosis' => 'نزلة شعبية (Acute bronchitis)', 'rank' => 'possible', 'for' => ['كحة من أسبوع'], 'against' => []],
            ['diagnosis' => 'التهاب رئوي (Pneumonia)', 'rank' => 'must_exclude', 'for' => ['حرارة 39'], 'against' => ['تنفس طبيعي']],
            ['diagnosis' => 'ربو (Asthma)', 'rank' => 'likely', 'for' => [], 'against' => []],
        ],
        'ask_or_check' => ['من إمتى الكحة؟'],
        'tests' => ['Chest X-ray'],
    ], $overrides);
}

function checkAnswer(array|string $answer, string $input = ''): array
{
    return (new ReviewResultChecker(new ReviewScrubber('سلمى حسن', ['+201005550143'])))
        ->check(is_string($answer) ? $answer : json_encode($answer, JSON_UNESCAPED_UNICODE), $input);
}

test('a well-formed answer is kept, must_exclude first, then likely, then possible', function () {
    $checked = checkAnswer(reviewAnswer());
    expect($checked['ok'])->toBeTrue()
        ->and(array_column($checked['result']['suggestions'], 'rank'))->toBe(['must_exclude', 'likely', 'possible']);
});

test('an answer that is not the schema is refused', function (array|string $answer, string $reason) {
    expect(checkAnswer($answer))->toBe(['ok' => false, 'reason' => $reason]);
})->with([
    'not JSON' => ['{"enough_info": true,', 'malformed'],
    'a missing key' => [array_diff_key(reviewAnswer(), ['tests' => true]), 'shape'],
    'an extra key' => [reviewAnswer(['score' => 9]), 'shape'],
    'an unknown rank' => [reviewAnswer(['suggestions' => [['diagnosis' => 'x', 'rank' => 'certain', 'for' => [], 'against' => []]]]), 'shape'],
    'five suggestions' => [reviewAnswer(['suggestions' => array_fill(0, 5, ['diagnosis' => 'x', 'rank' => 'possible', 'for' => [], 'against' => []])]), 'too_many'],
    'four lines for' => [reviewAnswer(['suggestions' => [['diagnosis' => 'x', 'rank' => 'possible', 'for' => ['a', 'b', 'c', 'd'], 'against' => []]]]), 'too_many'],
    'six questions' => [reviewAnswer(['ask_or_check' => array_fill(0, 6, 'س')]), 'too_many'],
    'six tests' => [reviewAnswer(['tests' => array_fill(0, 6, 'CBC')]), 'too_many'],
    'four red flags' => [reviewAnswer(['red_flags' => array_fill(0, 4, ['text' => 'x', 'why' => 'y'])]), 'too_many'],
    'a long name' => [reviewAnswer(['tests' => [str_repeat('x', 81)]]), 'too_long'],
    'a long line' => [reviewAnswer(['ask_or_check' => [str_repeat('س', 161)]]), 'too_long'],
]);

test('a dose in any form refuses the whole answer', function (string $line) {
    expect(checkAnswer(reviewAnswer(['ask_or_check' => [$line]])))->toBe(['ok' => false, 'reason' => 'dose']);
})->with([
    'mg' => ['Amoxicillin 500mg'], 'mcg' => ['B12 1000 mcg'], 'g' => ['Ceftriaxone 1 g'], 'ml' => ['شراب 5 ml'],
    'IU' => ['Vitamin D 50000 IU'], 'مجم' => ['باراسيتامول 500 مجم'], 'ملجم' => ['ميتفورمين 850 ملجم'], 'مل' => ['شراب 10 مل'],
    'وحدة' => ['أنسولين 10 وحدة'], 'قرص' => ['خد 2 قرص'], 'كبسولة' => ['1 كبسولة بعد الأكل'],
    'every N hours' => ['كل 8 ساعات'], 'times a day' => ['3 مرات يوميًا'], 'Arabic digits' => ['دوا ٥٠٠ مجم'],
]);

test('a dose the input already holds passes: a drug the patient already takes', function () {
    $answer = reviewAnswer(['suggestions' => [['diagnosis' => 'دوخة من الدوا (Drug side effect)', 'rank' => 'likely',
        'for' => ['بياخد Amlodipine 5mg'], 'against' => []]]]);
    expect(checkAnswer($answer, '{"current_meds":[{"name":"Amlodipine 5 mg"}]}')['ok'])->toBeTrue()
        ->and(checkAnswer($answer, '{"current_meds":[]}'))->toBe(['ok' => false, 'reason' => 'dose']);
});

test('a percentage, a link, a named study or guideline, or an identifying text refuses the whole answer', function (string $line, string $reason) {
    expect(checkAnswer(reviewAnswer(['ask_or_check' => [$line]])))->toBe(['ok' => false, 'reason' => $reason]);
})->with([
    ['احتمال 70%', 'percentage'], ['احتمال ٧٠٪', 'percentage'], ['نسبة 30 في المية', 'percentage'],
    ['شوف https://example.com', 'link'], ['زي ما في www.site', 'link'],
    ['حسب NICE guideline', 'source'], ['دراسة أثبتت ده', 'source'],
    ['اسأل سلمى عن الحرارة', 'identifying'], ['كلّمها على 01005550143', 'identifying'],
]);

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
    ['كلّمها على 01005550143', 'identifying'], ['رقمها ١٠٠ ٥٥٥ ٠١٤٣ ٢', 'identifying'], ['ابعت على salma@mail.co', 'identifying'],
]);

test('a word that is also part of the patient name does not refuse an answer: the provider never saw the name', function (string $name, string $line) {
    $checked = (new ReviewResultChecker(new ReviewScrubber($name, ['+201005550143'])))
        ->check(json_encode(reviewAnswer(['ask_or_check' => [$line]]), JSON_UNESCAPED_UNICODE), '');

    expect($checked['ok'])->toBeTrue();
})->with([
    ['محمد سليم', 'الرئة سليمة ومفيش صفير'],
    ['أحمد كامل', 'الفحص كامل من غير علامات خطر'],
    ['سلمى حسن', 'اسأل سلمى عن الحرارة'],
]);

test('a dose passes only when the input holds the same whole dose, not a longer number ending in it', function (string $line, string $input, bool $ok) {
    expect(checkAnswer(reviewAnswer(['ask_or_check' => [$line]]), $input)['ok'])->toBe($ok);
})->with([
    '5 mg in 15 mg' => ['بياخد 5 mg', '{"current_meds":[{"name":"Amlodipine 15 mg"}]}', false],
    '5 mg in 2.5 mg' => ['بياخد 5 mg', '{"current_meds":[{"name":"Bisoprolol 2.5 mg"}]}', false],
    '5 mg in 5 mcg' => ['بياخد 5 mg', '{"current_meds":[{"name":"X 5 mcg"}]}', false],
    '5 mg in 5mg' => ['بياخد 5 mg', '{"current_meds":[{"name":"Amlodipine 5mg"}]}', true],
    '5 mg in Arabic digits' => ['بياخد 5 مجم', '{"current_meds":[{"name":"أملوديبين ٥ مجم"}]}', true],
    '500 mg after a name' => ['Metformin 500 mg', '{"current_meds":[{"name":"Metformin500 mg"}]}', true],
]);

test('a dose is matched against the doses the input holds, as the input builder joins it', function (string $line, array $input, bool $ok) {
    $text = App\Support\Reviews\ReviewInputBuilder::text($input);
    expect(checkAnswer(reviewAnswer(['ask_or_check' => [$line]]), $text)['ok'])->toBe($ok);
})->with([
    'two drugs, the first one' => ['بياخد Amlodipine 5 mg يوميا', ['current_meds' => [['name' => 'Amlodipine 5 mg'], ['name' => 'Metformin 500 mg']]], true],
    'a frequency word for word' => ['بياخده كل 8 ساعات', ['current_meds' => [['name' => 'Paracetamol 500 mg', 'note' => 'كل 8 ساعات']]], true],
    'a laboratory value is not a dose taken' => ['أسبرين 100 mg', ['results' => 'سكر صايم 100 mg/dL'], false],
    'an Arabic decimal: 2.5 is not 5' => ['بياخد ٢٫٥ مجم', ['current_meds' => [['name' => 'بيسوبرولول 5 مجم']]], false],
    'an Arabic decimal the same' => ['بياخد ٢٫٥ مجم', ['current_meds' => [['name' => 'بيسوبرولول 2.5 مجم']]], true],
    '5 against an Arabic 2.5' => ['بياخد 5 مجم', ['current_meds' => [['name' => 'بيسوبرولول ٢٫٥ مجم']]], false],
]);

test('every common dose form and frequency refuses the answer', function (string $line) {
    expect(checkAnswer(reviewAnswer(['ask_or_check' => [$line]])))->toBe(['ok' => false, 'reason' => 'dose']);
})->with([
    ['Insulin 10 units'], ['KCl 20 mEq'], ['2 tabs'], ['1 tablet'], ['Omeprazole 20 mgs'], ['1 جرام سيفترياكسون'],
    ['500 ملليجرام'], ['3 نقط'], ['2 بخة'], ['1 أمبول'], ['2 ملعقة'], ['Amoxicillin bid'], ['twice daily'], ['every 8 hours'],
]);

test('a laboratory value is a concentration, not a dose', function (string $line) {
    expect(checkAnswer(reviewAnswer(['ask_or_check' => [$line]]))['ok'])->toBeTrue();
})->with([
    ['الهيموجلوبين أقل من 12 g/dL'], ['سكر صايم فوق 126 mg/dL'], ['بوتاسيوم 5 mg / L'], ['CRP أعلى من 10 mg/l'], ['جلوكوز 100 مجم/ديسيلتر'],
]);

test('a dose next to a concentration is still a dose', function () {
    expect(checkAnswer(reviewAnswer(['ask_or_check' => ['لو السكر فوق 200 mg/dL زوّد 500 mg']])))->toBe(['ok' => false, 'reason' => 'dose']);
});

<?php

use App\Support\Forms\FormSchema;

/**
 * contract/form-schema-cases.json: the same table web/src/domain/formSchema.test.ts runs.
 */
function formCases(): array
{
    return json_decode(file_get_contents(dirname(__DIR__, 3).'/contract/form-schema-cases.json'), true, flags: JSON_THROW_ON_ERROR);
}

/** "@repeat:ض:501" is 501 of "ض", so the file stays readable. */
function expandFormCase(mixed $value): mixed
{
    if (is_string($value) && str_starts_with($value, '@repeat:')) {
        [, $text, $count] = explode(':', $value);

        return str_repeat($text, (int) $count);
    }
    if (is_array($value)) {
        return array_map(fn ($entry) => expandFormCase($entry), $value);
    }

    return $value;
}

test('every definition case reads as the contract says', function (array $case) {
    $schema = array_key_exists('schema', $case) ? expandFormCase($case['schema']) : formCases()['definitions'][$case['definition']];
    expect(FormSchema::definitionProblem($schema, $case['system'])[2] ?? null)->toBe($case['problem']);
})->with(fn () => array_combine(
    array_column(formCases()['definition_cases'], 'name'),
    array_map(fn ($case) => [$case], formCases()['definition_cases']),
));

test('every data case reads as the contract says', function (array $case) {
    $problem = FormSchema::dataProblem(formCases()['definitions'][$case['definition']], expandFormCase($case['data']));
    expect($problem[2] ?? null)->toBe($case['problem']);
    if ($case['problem'] !== null) {
        expect($problem[1])->toBe($case['field'] ?? null);
    }
})->with(fn () => array_combine(
    array_column(formCases()['data_cases'], 'name'),
    array_map(fn ($case) => [$case], formCases()['data_cases']),
));

test('the FDI numbers are 32 permanent and 20 primary', function () {
    expect(FormSchema::teeth())->toHaveCount(52)->toContain('11', '48', '51', '85')->not->toContain('19', '56');
});

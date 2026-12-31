<?php

use App\Support\Turn\TurnCalculator;

/** contract/turn-cases.json: the same table the web's src/domain/turn.test.ts runs. */
$turnCases = json_decode(file_get_contents(__DIR__.'/../../../contract/turn-cases.json'), true, 32, JSON_THROW_ON_ERROR)['cases'];

test('the default near setting is the contract\'s, as the web\'s is', function () {
    $contract = json_decode(file_get_contents(__DIR__.'/../../../contract/turn-cases.json'), true, 32, JSON_THROW_ON_ERROR);

    expect(TurnCalculator::DEFAULT_NEAR_AT)->toBe($contract['default_near_at']);
});

test('there are at least 40 shared cases', function () use ($turnCases) {
    expect(count($turnCases))->toBeGreaterThanOrEqual(40);
});

test('the turn of each shared case', function (array $case) {
    expect(TurnCalculator::compute($case['input']))->toBe($case['expected']);
})->with(array_combine(array_column($turnCases, 'name'), array_map(fn ($case) => [$case], $turnCases)));

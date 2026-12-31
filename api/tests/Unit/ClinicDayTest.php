<?php

use App\Support\CairoText;
use App\Support\ClinicDay;
use Illuminate\Support\Carbon;

/** contract/clinic-day-cases.json: the same table the web's src/domain/clinicDay.test.ts runs. */
$clinicDayCases = json_decode(file_get_contents(__DIR__.'/../../../contract/clinic-day-cases.json'), true, 32, JSON_THROW_ON_ERROR);
$named = fn (array $cases) => array_combine(array_column($cases, 'name'), array_map(fn ($case) => [$case], $cases));

test('the clinic day ends at the contract\'s hour, as the web\'s does', function () use ($clinicDayCases) {
    expect(ClinicDay::ENDS_AT)->toBe($clinicDayCases['day_ends_at']);
});

test('the clinic day of each shared instant', function (array $case) {
    expect(ClinicDay::of($case['instant']))->toBe($case['clinic_day'])
        ->and(Carbon::parse($case['instant'])->setTimezone('Africa/Cairo')->toDateString())->toBe($case['calendar_day']);
})->with($named($clinicDayCases['day_of']));

test('the instant of each shared clinic day and time', function (array $case) {
    $instant = ClinicDay::instant($case['day'], $case['time']);

    expect($instant->format('Y-m-d\TH:i:s.v\Z'))->toBe($case['instant'])
        ->and(ClinicDay::of($instant))->toBe($case['day']);
})->with($named($clinicDayCases['instant_of']));

test('the minutes of each shared session, or its refusal', function (array $case) {
    expect(ClinicDay::session($case['start'], $case['end']))
        ->toBe($case['valid'] ? ['start' => $case['start_minute'], 'end' => $case['end_minute']] : null);
})->with($named($clinicDayCases['sessions']));

test('whether each shared pair of sessions overlaps', function (array $case) {
    expect(ClinicDay::overlap($case['a'][0], $case['a'][1], $case['b'][0], $case['b'][1]))->toBe($case['overlap'])
        ->and(ClinicDay::overlap($case['b'][0], $case['b'][1], $case['a'][0], $case['a'][1]))->toBe($case['overlap']);
})->with($named($clinicDayCases['overlaps']));

test('the words of each shared time after midnight', function (array $case) {
    expect(CairoText::afterMidnight($case['instant']))->toBe($case['text']);
})->with($named($clinicDayCases['words']));

test('a visit after midnight is written with its real date and the night before it, never the evening\'s date with ص', function () {
    expect(CairoText::visitDayAndTime('2026-12-31', '2026-12-31T22:30:00Z'))->toBe(['الجمعة 1 يناير', '12:30 بعد نص الليل (ليلة الخميس على الجمعة)'])
        ->and(CairoText::visitDayAndTime('2026-12-31', '2026-12-31T18:00:00Z'))->toBe(['الخميس 31 ديسمبر', '8:00 م'])
        ->and(CairoText::visitDayAndTime('2026-12-31', null))->toBe(['الخميس 31 ديسمبر', null]);
});

test('today is the clinic day of now: 00:30 is still the evening before, 06:00 is the new day', function () {
    Carbon::setTestNow('2026-12-31T22:30:00Z');
    expect(ClinicDay::today())->toBe('2026-12-31');
    Carbon::setTestNow('2027-01-01T04:00:00Z');
    expect(ClinicDay::today())->toBe('2027-01-01');
    Carbon::setTestNow();
});

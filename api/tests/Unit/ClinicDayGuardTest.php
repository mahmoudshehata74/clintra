<?php

/**
 * START-5: the clinic's day ends at 06:00 Cairo. The API takes a day from the
 * clock through App\Support\ClinicDay (ClinicDay::today(), ClinicDay::of()),
 * SQL through clinic_day() and clinic_time(). This fails when new code takes
 * one any other way; each use that really is calendar, or a sync window, is
 * listed here with its reason (local/build/clinic-day-uses.md), as the web's
 * lint rule does in web/eslint.config.js.
 */
const CLOCK_DAY_PATTERN = "/(now|today)\\([^)]*\\)[^;]*->(toDateString|startOfDay|format\\('Y)|(setTimezone|tz)\\('Africa\\/Cairo'\\)[^;]*->toDateString|Carbon(Immutable)?::today|\\btoday\\(\\)|CURRENT_DATE|current_date|AT TIME ZONE 'Africa\\/Cairo'\\)::date|v_local::date/";

/** file => how many such reads it may hold, and why. */
const CALENDAR_DAY_USES = [
    'app/Support/CairoText.php' => 1, // A visit after midnight is written with its real date (START-5, decision 5).
    'app/Support/ClinicDay.php' => 1, // ClinicDay::today() itself.
    'app/Support/Reviews/ReviewInputSource.php' => 1, // An age from a birth year (calendar).
    'app/Support/Sync/DeviceAuditPuller.php' => 1, // The first audit pull's window of days.
    'app/Support/Sync/SyncBootstrapPuller.php' => 4, // Sync windows, and follow-up due dates (picked on a calendar).
    'app/Support/Sync/SyncOpApplier.php' => 2, // A birth year, and an attachment's "taken on" (calendar).
];

test('the API takes a day from the clock only through ClinicDay, or where the calendar is meant', function () {
    $root = dirname(__DIR__, 2);
    $found = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/app', FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }
        $count = preg_match_all(CLOCK_DAY_PATTERN, (string) file_get_contents($file->getPathname()));
        if ($count > 0) {
            $found[str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1))] = $count;
        }
    }
    ksort($found);
    $allowed = CALENDAR_DAY_USES;
    ksort($allowed);

    expect($found)->toBe($allowed);
});

test('migrations after the clinic day take a day from an instant only through clinic_day()', function () {
    $root = dirname(__DIR__, 2).'/database/migrations';
    $late = array_filter(scandir($root), fn (string $name) => strcmp($name, '2026_09_12_000106_clinic_day.php') > 0);
    $found = [];
    foreach ($late as $name) {
        if (preg_match_all(CLOCK_DAY_PATTERN, (string) file_get_contents($root.'/'.$name)) > 0) {
            $found[] = $name;
        }
    }

    expect($found)->toBe([]);
});

<?php

use App\Support\Reviews\ReviewScrubber;

/** AI.md's "Input": what could name the patient leaves a review's text as "[محذوف]". */
const SCRUB_REMOVED = ReviewScrubber::REMOVED;

test('the name and each part of it go, with letter variants folded', function () {
    $scrubber = new ReviewScrubber('سلمى أحمد عبد الرحمن');
    expect($scrubber->scrub('سلمي جات مع احمد أخوها'))->toBe(SCRUB_REMOVED.' جات مع '.SCRUB_REMOVED.' أخوها')
        // Joined parts: not sure, so removed.
        ->and($scrubber->scrub('عبدالرحمن'))->toBe(SCRUB_REMOVED)
        ->and($scrubber->scrub('الرحمن'))->toBe(SCRUB_REMOVED)
        ->and($scrubber->scrub('عبد'))->toBe(SCRUB_REMOVED);
});

test('a joined prefix does not hide a part of the name', function () {
    $scrubber = new ReviewScrubber('منى السيد');
    expect($scrubber->scrub('ومنى قالت'))->toBe(SCRUB_REMOVED.' قالت')
        ->and($scrubber->scrub('لمنى وبالسيد'))->toBe(SCRUB_REMOVED.' '.SCRUB_REMOVED)
        ->and($scrubber->scrub('السيد وسيد'))->toBe(SCRUB_REMOVED.' '.SCRUB_REMOVED);
});

test('a name that is also a common word is removed all the same', function () {
    $scrubber = new ReviewScrubber('أمل نور');
    expect($scrubber->scrub('فقد الأمل في العلاج والنور بيضايقه'))->toBe('فقد '.SCRUB_REMOVED.' في العلاج '.SCRUB_REMOVED.' بيضايقه');
});

test('a part shorter than 3 letters stays, and marks and tatweel do not hide a part', function () {
    $scrubber = new ReviewScrubber('لي كريـم');
    expect($scrubber->scrub('لي كريم كرِيم'))->toBe('لي '.SCRUB_REMOVED.' '.SCRUB_REMOVED);
});

test('phones on the record, runs of 7 digits in either digit set, emails and links go', function () {
    $scrubber = new ReviewScrubber('كريم فتحي', ['+201005550143']);
    expect($scrubber->scrub('تليفونه 0100 555 0143'))->toBe('تليفونه '.SCRUB_REMOVED)
        ->and($scrubber->scrub('رقم ١٢٣٤٥٦٧٨'))->toBe('رقم '.SCRUB_REMOVED)
        ->and($scrubber->scrub('الكود 1234-567'))->toBe('الكود '.SCRUB_REMOVED)
        ->and($scrubber->scrub('ابعت على a.b@mail.com أو https://x.example/y'))->toBe('ابعت على '.SCRUB_REMOVED.' أو '.SCRUB_REMOVED)
        // Readings keep their numbers: fewer than 7 digits in a run.
        ->and($scrubber->scrub('ضغط 120/80 نبض 75 حرارة 37.5'))->toBe('ضغط 120/80 نبض 75 حرارة 37.5');
});

test('it says whether it would still change a text', function () {
    $scrubber = new ReviewScrubber('سلمى');
    expect($scrubber->wouldChange('التهاب حلق'))->toBeFalse()
        ->and($scrubber->wouldChange('سلمى تعبانة'))->toBeTrue();
});

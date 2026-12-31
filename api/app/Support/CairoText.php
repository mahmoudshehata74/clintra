<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/** A clinic day and time as the app writes them for a patient (web/src/domain/displayDate.ts): "الاثنين 28 ديسمبر", "3:30 م". */
final class CairoText
{
    private const WEEKDAYS = ['الأحد', 'الاثنين', 'الثلاثاء', 'الأربعاء', 'الخميس', 'الجمعة', 'السبت'];

    private const MONTHS = ['يناير', 'فبراير', 'مارس', 'أبريل', 'مايو', 'يونيو', 'يوليو', 'أغسطس', 'سبتمبر', 'أكتوبر', 'نوفمبر', 'ديسمبر'];

    public static function day(string $date): string
    {
        $day = Carbon::parse($date, 'Africa/Cairo');

        return self::WEEKDAYS[$day->dayOfWeek].' '.$day->day.' '.self::MONTHS[$day->month - 1];
    }

    /** Null for a queue visit, which has no time. */
    public static function time(?string $instant): ?string
    {
        if ($instant === null) {
            return null;
        }
        $at = Carbon::parse($instant)->setTimezone('Africa/Cairo');

        return $at->format('g:i').' '.($at->hour < 12 ? 'ص' : 'م');
    }

    /**
     * A day and a time after midnight as a patient must read them, so that nobody comes a day late (START-5):
     * "الجمعة 12:30 بعد نص الليل (ليلة الجمعة)" for 00:30 on Friday — the real date's weekday and the night before it.
     * Null outside 00:00 to 05:59. web/src/domain/displayDate.ts afterMidnightText writes the same.
     */
    public static function afterMidnight(?string $instant): ?string
    {
        $time = self::afterMidnightTime($instant);

        return $time === null ? null : self::WEEKDAYS[Carbon::parse($instant)->setTimezone('Africa/Cairo')->dayOfWeek].' '.$time;
    }

    /** The time part of afterMidnight(): "12:30 بعد نص الليل (ليلة الجمعة)", or null outside 00:00 to 05:59. */
    public static function afterMidnightTime(?string $instant): ?string
    {
        if ($instant === null) {
            return null;
        }
        $at = Carbon::parse($instant)->setTimezone('Africa/Cairo');
        if (! ClinicDay::isAfterMidnight($at->format('H:i'))) {
            return null;
        }

        return $at->format('g:i').' بعد نص الليل (ليلة '.self::WEEKDAYS[$at->dayOfWeek].')';
    }

    /**
     * A visit's day and time for a patient: the clinic day and "3:30 م", or, after midnight, the real date and
     * afterMidnightTime() — "الجمعة 1 يناير" and "12:30 بعد نص الليل (ليلة الجمعة)", never the evening's date with
     * "12:30 ص". A queue visit's time is null.
     *
     * @return array{0: string, 1: ?string}
     */
    public static function visitDayAndTime(string $visitDate, ?string $scheduledAt): array
    {
        $late = self::afterMidnightTime($scheduledAt);
        if ($late !== null) {
            return [self::day(Carbon::parse($scheduledAt)->setTimezone('Africa/Cairo')->toDateString()), $late];
        }

        return [self::day($visitDate), self::time($scheduledAt)];
    }
}

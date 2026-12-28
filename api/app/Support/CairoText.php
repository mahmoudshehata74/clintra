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
}

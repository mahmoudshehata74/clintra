<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * The clinic's day (START-5): it ends at 06:00 on the Cairo wall clock, not
 * at midnight, so an evening clinic working until 01:00 is still on its
 * evening's day. `visits.visit_date`, `day_state.date` and every "today" of
 * the clinic's own screens are clinic days. The web's twin is
 * web/src/domain/time.ts, SQL's is clinic_day() and clinic_time()
 * (2026_09_12_000106), all three held together by
 * contract/clinic-day-cases.json.
 */
final class ClinicDay
{
    public const ENDS_AT = '06:00';

    private const ENDS_AT_MINUTES = 6 * 60;

    private const MINUTES_PER_DAY = 24 * 60;

    private const ZONE = 'Africa/Cairo';

    /** The clinic day ("Y-m-d") an instant belongs to: its Cairo date, or the date before from 00:00 to 05:59. */
    public static function of(CarbonInterface|string $instant): string
    {
        $local = CarbonImmutable::parse($instant)->setTimezone(self::ZONE);

        return ($local->hour < self::ENDS_AT_MINUTES / 60 ? $local->subDay() : $local)->toDateString();
    }

    /** Today's clinic day. */
    public static function today(): string
    {
        return self::of(CarbonImmutable::now());
    }

    /** The real instant of a clock time on a clinic day: 00:00 to 05:59 are on the next calendar date. */
    public static function instant(string $day, string $time): CarbonImmutable
    {
        $date = CarbonImmutable::parse($day, self::ZONE);
        if (self::isAfterMidnight($time)) {
            $date = $date->addDay();
        }

        return CarbonImmutable::parse($date->toDateString().' '.$time, self::ZONE)->utc();
    }

    /** The first instant of a clinic day (its 06:00). */
    public static function start(string $day): CarbonImmutable
    {
        return self::instant($day, self::ENDS_AT);
    }

    /** The first instant after a clinic day (the next day's 06:00). */
    public static function end(string $day): CarbonImmutable
    {
        return self::start(CarbonImmutable::parse($day)->addDay()->toDateString());
    }

    /** Minutes after the clinic day's start of a clock time ("HH:MM" or "HH:MM:SS"): 06:00 is 0, 00:30 is 1110. */
    public static function minutes(string $time): int
    {
        [$hour, $minute] = array_map('intval', explode(':', $time));

        return ($hour * 60 + $minute - self::ENDS_AT_MINUTES + self::MINUTES_PER_DAY) % self::MINUTES_PER_DAY;
    }

    /** Whether a clock time is after midnight on the clinic day (00:00 to 05:59). */
    public static function isAfterMidnight(string $time): bool
    {
        return self::minutes($time) >= self::MINUTES_PER_DAY - self::ENDS_AT_MINUTES;
    }

    /**
     * A session's start and end as minutes after its clinic day's start, or null when refused: an end before the start
     * is the next morning, up to 06:00 (1440); an end equal to the start, or past 06:00, is refused.
     *
     * @return array{start: int, end: int}|null
     */
    public static function session(string $start, string $end): ?array
    {
        $from = self::minutes($start);
        if ($from === self::minutes($end)) {
            return null;
        }
        $to = self::minutes($end) === 0 ? self::MINUTES_PER_DAY : self::minutes($end);

        return $to > $from ? ['start' => $from, 'end' => $to] : null;
    }

    /** Whether two sessions of one clinic day overlap; touching is not overlapping, and a refused one overlaps nothing. */
    public static function overlap(string $startA, string $endA, string $startB, string $endB): bool
    {
        $a = self::session($startA, $endA);
        $b = self::session($startB, $endB);

        return $a !== null && $b !== null && $a['start'] < $b['end'] && $b['start'] < $a['end'];
    }
}

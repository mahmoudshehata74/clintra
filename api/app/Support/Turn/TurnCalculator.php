<?php

namespace App\Support\Turn;

/**
 * The live turn (TURN.md, part 1): how many are ahead of a patient and about
 * when they will be called, from the day's visits of one doctor at one
 * branch. The same pure rule as the web's src/domain/turn.ts, held together
 * by contract/turn-cases.json; read that file's doc comment for the rule.
 * Input and output use the same snake_case keys, instants as ISO 8601.
 */
final class TurnCalculator
{
    public const SLOT_GRACE_MINUTES = 15;

    public const TODAY_MEDIAN_AFTER = 2;

    public const HISTORY_MEDIAN_AFTER = 10;

    public const NO_TIME_AFTER_MINUTES = 5;

    public const STALE_AFTER_MINUTES = 10;

    public const QUIET_AFTER_MINUTES = 30;

    public const QUIET_AFTER_MEDIANS = 3;

    /** "نبّهه لما يفضل قدامه" until the owner sets the branch's own (turn_settings); the web's DEFAULT_NEAR_AT. */
    public const DEFAULT_NEAR_AT = 4;

    private const MINUTE = 60_000;

    private const FIVE = 5 * self::MINUTE;

    private const ONE_TIME_WITHIN = 10 * self::MINUTE;

    private const HOLDS_PLACE = ['booked', 'confirmed', 'arrived'];

    private const NOT_ARRIVED = ['booked', 'confirmed'];

    private const CALLED = ['in_room', 'completed'];

    private const CAME = ['arrived', 'in_room', 'completed'];

    private const GONE = ['cancelled', 'no_show', 'rescheduled'];

    /**
     * @param  array{mode: string, now: string, delay_minutes: int, session_start: ?string, history_median: ?int, history_count: int,
     *     visits: list<array{status: string, position: int, scheduled_at: ?string, arrived_at: ?string, started_at: ?string, ended_at: ?string}>,
     *     mine: int, near_at: int, synced_at: ?string}  $input
     * @return array{state: string, number: ?int, ahead: int, from: ?string, to: ?string, late_minutes: int, starts_at: ?string,
     *     offline: bool, quiet_minutes: ?int}
     */
    public static function compute(array $input): array
    {
        $now = self::ms($input['now']);
        $visits = array_values($input['visits']);
        $mine = $visits[$input['mine']] ?? null;
        $mode = $input['mode'];
        $number = $mode === 'queue' && $mine !== null ? (int) $mine['position'] : null;
        $late = max(0, (int) $input['delay_minutes']);
        $result = fn (string $state, array $extra = []) => array_merge(
            ['state' => $state, 'number' => $number, 'ahead' => 0, 'from' => null, 'to' => null, 'late_minutes' => $late, 'starts_at' => null,
                'offline' => false, 'quiet_minutes' => null],
            $extra,
        );

        if ($mine === null || in_array($mine['status'], self::GONE, true)) {
            return $result('gone');
        }
        if ($mine['status'] === 'completed') {
            return $result('done');
        }
        if ($mine['status'] === 'in_room') {
            return $result('your_turn');
        }
        $syncAge = $input['synced_at'] === null ? 0 : ($now - self::ms($input['synced_at'])) / self::MINUTE;
        // The doctor has started once any visit of the day was called, even one cancelled in the room since.
        $started = array_filter($visits, fn (array $visit) => $visit['started_at'] !== null) !== [];
        $startsAt = $input['session_start'] === null ? null : self::ms($input['session_start']) + $late * self::MINUTE;
        // Before the start with nobody called the clinic's devices are often off: staleness does not matter yet.
        $offline = $syncAge > self::STALE_AFTER_MINUTES;
        if ($offline && ($started || ($startsAt !== null && $now >= $startsAt))) {
            return $result('stale');
        }

        $order = self::callOrder($mode, $visits);
        $myRank = array_search($input['mine'], $order, true);
        $passed = self::passedRanks($mode, array_map(fn (int $i) => $visits[$i], $order), $now);
        $before = array_map(fn (int $i) => $visits[$i], array_slice($order, 0, $myRank));
        $inRoom = array_values(array_filter($visits, fn (array $visit, int $i) => $i !== $input['mine'] && $visit['status'] === 'in_room', ARRAY_FILTER_USE_BOTH));
        $lapsed = fn (array $visit) => $mode === 'slots' && in_array($visit['status'], self::NOT_ARRIVED, true)
            && $visit['scheduled_at'] !== null && $now > self::ms($visit['scheduled_at']) + self::SLOT_GRACE_MINUTES * self::MINUTE;
        // Someone whose turn passed is not ahead of anybody, until they arrive.
        $waitingBefore = array_values(array_filter($before, fn (array $visit, int $rank) => in_array($visit['status'], self::HOLDS_PLACE, true)
            && ! $lapsed($visit) && ! isset($passed[$rank]), ARRAY_FILTER_USE_BOTH));
        $ahead = count($inRoom) + count($waitingBefore);

        if (isset($passed[$myRank])) {
            return $result('passed', ['ahead' => $ahead]);
        }

        $base = $started || $startsAt === null ? $now : max($now, $startsAt);

        $from = $to = null;
        $median = self::median($input);
        $quiet = $offline ? null : self::quietMinutes($visits, $now, $started, $startsAt, $median);
        if ($median !== null && $syncAge <= self::NO_TIME_AFTER_MINUTES && $quiet === null) {
            $each = $median * self::MINUTE;
            $room = 0;
            foreach ($inRoom as $visit) {
                $elapsed = $visit['started_at'] === null ? 0 : $now - self::ms($visit['started_at']);
                $room += max($each - $elapsed, $each / 4);
            }
            $arrived = count(array_filter($waitingBefore, fn (array $visit) => $visit['status'] === 'arrived'));
            $early = $base + $room + $arrived * $each;
            $lateEnd = $base + $room + count($waitingBefore) * $each;
            if ($mode === 'slots' && $mine['scheduled_at'] !== null) {
                $early = max($early, self::ms($mine['scheduled_at']));
                $lateEnd = max($lateEnd, self::ms($mine['scheduled_at']));
            }
            $from = (int) (floor($early / self::FIVE) * self::FIVE);
            $to = (int) (ceil($lateEnd / self::FIVE) * self::FIVE);
            if ($to - $from <= self::ONE_TIME_WITHIN) {
                $from = $to = (int) (self::roundHalfUp(($from + $to) / 2 / self::FIVE) * self::FIVE);
            }
        }
        $times = ['ahead' => $ahead, 'from' => $from === null ? null : self::iso($from), 'to' => $to === null ? null : self::iso($to),
            'offline' => $offline, 'quiet_minutes' => $quiet];

        if (! $started) {
            return $result('not_started', $times + ['starts_at' => $startsAt === null ? null : self::iso((int) (self::roundHalfUp($startsAt / self::FIVE) * self::FIVE))]);
        }
        if ($waitingBefore === []) {
            return $result('next', $times);
        }

        return $result($ahead <= $input['near_at'] ? 'near' : 'waiting', $times);
    }

    /**
     * Sitting in the clinic waiting at $time: arrived by then and not called by then, whatever the status is now. A
     * patient who waited and left, marked cancelled or missed since, was still sitting at a call made while they
     * waited. An arrived visit with no time sits since the start. One moved to another time (rescheduled) never sits:
     * that patient no longer waits for this turn.
     */
    private static function sittingAt(array $visit, int $time): bool
    {
        $arrivedAt = $visit['arrived_at'] ?? null;

        return $visit['status'] !== 'rescheduled'
            && ($arrivedAt === null ? in_array($visit['status'], self::CAME, true) : self::ms($arrivedAt) <= $time)
            && ($visit['started_at'] === null || self::ms($visit['started_at']) > $time);
    }

    /**
     * The ranks, in call order, of the visits whose turn has passed: not arrived, and someone after them was called
     * while nobody before them sat in the clinic waiting. With somebody waiting, the call was a jump (an urgent case)
     * and says nothing about the rest. In slots mode, only a call at or after their own time counts. Decided at the
     * time of each call, so a late patient walking in afterwards changes nothing.
     *
     * @param  list<array<string, mixed>>  $visits  in call order
     * @return array<int, true>
     */
    private static function passedRanks(string $mode, array $visits, int $now): array
    {
        $calls = [];
        foreach ($visits as $rank => $visit) {
            if (! in_array($visit['status'], self::CALLED, true) || ($mode === 'slots' && $visit['started_at'] === null)) {
                continue;
            }
            $time = $visit['started_at'] === null ? $now : self::ms($visit['started_at']);
            $sitting = PHP_INT_MAX;
            foreach ($visits as $other => $candidate) {
                if (self::sittingAt($candidate, $time)) {
                    $sitting = $other;
                    break;
                }
            }
            $calls[] = ['rank' => $rank, 'time' => $time, 'first_sitting' => $sitting];
        }
        $passed = [];
        foreach ($visits as $rank => $visit) {
            if (! in_array($visit['status'], self::NOT_ARRIVED, true)) {
                continue;
            }
            $own = $mode === 'slots' && $visit['scheduled_at'] !== null ? self::ms($visit['scheduled_at']) : null;
            foreach ($calls as $call) {
                if ($call['rank'] > $rank && $call['first_sitting'] >= $rank && ($own === null || $call['time'] >= $own)) {
                    $passed[$rank] = true;
                    break;
                }
            }
        }

        return $passed;
    }

    /**
     * Minutes since the queue last moved (the day's newest arrival, call or end; the session's start counts as one),
     * once the session has started, when that is over 30 minutes and over 3 medians; else null. The device that runs
     * the queue may be the one offline while another keeps the clinic fresh.
     *
     * @param  list<array<string, mixed>>  $visits
     */
    private static function quietMinutes(array $visits, int $now, bool $started, ?int $startsAt, ?int $median): ?int
    {
        if (! $started && ($startsAt === null || $now < $startsAt)) {
            return null;
        }
        $last = $startsAt;
        foreach ($visits as $visit) {
            foreach ([$visit['arrived_at'] ?? null, $visit['started_at'], $visit['ended_at']] as $instant) {
                if ($instant !== null) {
                    $last = max($last ?? PHP_INT_MIN, self::ms($instant));
                }
            }
        }
        if ($last === null) {
            return null;
        }
        $minutes = ($now - $last) / self::MINUTE;
        $threshold = max(self::QUIET_AFTER_MINUTES, $median === null ? 0 : self::QUIET_AFTER_MEDIANS * $median);

        return $minutes > $threshold ? (int) floor($minutes) : null;
    }

    /** Today's median once 2 consultations are done, else the doctor's recent one if it holds 10, else none. */
    public static function median(array $input): ?int
    {
        $today = [];
        foreach ($input['visits'] as $visit) {
            if ($visit['status'] === 'completed' && $visit['started_at'] !== null && $visit['ended_at'] !== null) {
                $today[] = (self::ms($visit['ended_at']) - self::ms($visit['started_at'])) / self::MINUTE;
            }
        }
        if (count($today) >= self::TODAY_MEDIAN_AFTER) {
            sort($today);
            $middle = intdiv(count($today), 2);
            $value = count($today) % 2 === 0 ? ($today[$middle - 1] + $today[$middle]) / 2 : $today[$middle];

            return (int) self::roundHalfUp($value);
        }

        return $input['history_median'] !== null && $input['history_count'] >= self::HISTORY_MEDIAN_AFTER ? (int) $input['history_median'] : null;
    }

    /**
     * @param  list<array{status: string, position: int, scheduled_at: ?string}>  $visits
     * @return list<int>
     */
    private static function callOrder(string $mode, array $visits): array
    {
        $order = array_keys($visits);
        usort($order, function (int $a, int $b) use ($mode, $visits) {
            [$left, $right] = [$visits[$a], $visits[$b]];
            if ($mode === 'slots' && $left['scheduled_at'] !== null && $right['scheduled_at'] !== null) {
                $x = self::ms($left['scheduled_at']);
                $y = self::ms($right['scheduled_at']);
                if ($x !== $y) {
                    return $x <=> $y;
                }
            }

            return [$left['position'], $a] <=> [$right['position'], $b];
        });

        return $order;
    }

    /** JavaScript's Math.round: halves go up. */
    private static function roundHalfUp(float $value): float
    {
        return floor($value + 0.5);
    }

    private static function ms(string $instant): int
    {
        $date = new \DateTimeImmutable($instant);

        return $date->getTimestamp() * 1000 + intdiv((int) $date->format('u'), 1000);
    }

    private static function iso(int $ms): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', intdiv($ms, 1000));
    }
}

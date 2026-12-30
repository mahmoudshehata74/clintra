<?php

namespace App\Support\Turn;

use App\Support\CairoText;

/**
 * What the patient's page shows on the visit's day (screen 33), from
 * link_page()'s `turn` facts and TurnCalculator: the design's states and
 * words, its buttons, how fresh the clinic's numbers are, and how often the
 * page reloads itself. Never a name, a service or anything of another patient:
 * the facts hold none.
 */
final class TurnPage
{
    /** A late doctor is said from this many minutes of declared delay (the front desk's own threshold). */
    public const LATE_FROM_MINUTES = 15;

    /**
     * @param  array<string, mixed>  $turn  link_page()'s `turn`
     * @param  string|null  $phone  the branch's phone, as read aloud
     * @return array{state: string, ahead: ?int, dots: int, ahead_class: string, big: ?string, big_class: string, eta: ?string,
     *     line: ?string, phone_line: ?string, buttons: list<array{0: string, 1: string, 2: string}>, note: ?string,
     *     fresh: ?string, fresh_phone: bool, refresh: ?int}|null  null: the page of the days before (every device off
     *     before a session whose start is not known)
     */
    public static function view(array $turn, ?string $response, ?string $phone, string $clinic, string $now): ?array
    {
        $visits = array_values($turn['visits'] ?? []);
        $mine = (int) ($turn['mine'] ?? -1);
        $median = $turn['history_median'] ?? null;
        // Never synced: as stale as can be (a device's own preview passes null for "fresh"; the server never does).
        $syncedAt = $turn['synced_at'] ?? '1970-01-01T00:00:00Z';
        $result = TurnCalculator::compute([
            'mode' => $turn['mode'] === 'slots' ? 'slots' : 'queue',
            'now' => $now,
            'delay_minutes' => (int) ($turn['delay_minutes'] ?? 0),
            'session_start' => $turn['session_start'] ?? null,
            'history_median' => $median === null ? null : (int) floor((float) $median + 0.5),
            'history_count' => (int) ($turn['history_count'] ?? 0),
            'visits' => array_map(fn (array $visit) => [
                'status' => (string) $visit['status'], 'position' => (int) $visit['position'], 'scheduled_at' => $visit['scheduled_at'] ?? null,
                'arrived_at' => $visit['arrived_at'] ?? null, 'started_at' => $visit['started_at'] ?? null, 'ended_at' => $visit['ended_at'] ?? null,
            ], $visits),
            'mine' => $mine,
            'near_at' => (int) ($turn['near_at'] ?? TurnCalculator::DEFAULT_NEAR_AT),
            'synced_at' => $syncedAt,
        ]);
        $arrived = ($visits[$mine]['status'] ?? null) === 'arrived';
        $age = (int) floor((strtotime($now) - strtotime($syncedAt)) / 60);
        $eta = self::eta($result);
        $lateNote = $result['late_minutes'] >= self::LATE_FROM_MINUTES
            ? "الدكتور متأخر حوالي {$result['late_minutes']} دقيقة. متستعجلش." : null;
        $onWay = $response === 'on_way';
        $moving = $onWay ? [] : [['on_way', 'أنا في الطريق', 'big']];
        $postpone = ['postpone', 'عايز أأجّل', 'big o'];
        $view = ['state' => $result['state'], 'ahead' => null, 'dots' => 0, 'ahead_class' => '', 'big' => null, 'big_class' => '',
            'eta' => null, 'line' => null, 'phone_line' => null, 'buttons' => [], 'note' => $onWay ? 'قلتلنا إنك في الطريق.' : null,
            'fresh' => self::fresh($age), 'fresh_phone' => false, 'refresh' => 60];
        // The queue has not moved for a while: the count stands, without a time, and the freshness line says so.
        $quiet = $result['quiet_minutes'] !== null;
        if ($quiet) {
            $call = $phone !== null && $phone !== '';
            $view['fresh'] = "آخر حركة في الدور من {$result['quiet_minutes']} دقيقة.".($call ? ' لو قلقان اتصل: ' : '');
            $view['fresh_phone'] = $call;
        }

        switch ($result['state']) {
            case 'not_started':
                $starts = $result['starts_at'] === null ? null : CairoText::time($result['starts_at']);
                $mineAt = $visits[$mine]['scheduled_at'] ?? null;
                // Every device off before the session: no count (it may be old), no freshness line; with no known start,
                // the page of the days before.
                if ($result['offline']) {
                    return $starts === null ? null : array_merge($view, [
                        'big' => $result['number'] !== null ? "نمرتك {$result['number']}" : ($mineAt !== null ? 'ميعادك '.CairoText::time($mineAt) : null),
                        'eta' => "الدكتور بيبدأ حوالي {$starts}", 'line' => $lateNote ?? 'متنزلش دلوقتي.', 'buttons' => [$postpone],
                        'fresh' => null, 'refresh' => 300]);
                }
                // Past the start with nothing moving, the clinic may be running on a device that is offline: the count,
                // and neither a start time already gone nor "don't come yet".
                if ($quiet) {
                    return array_merge($view, ['ahead' => $result['ahead'], 'dots' => $result['ahead'],
                        'line' => $lateNote ?? ($result['number'] !== null ? "نمرتك {$result['number']}."
                            : ($mineAt !== null ? 'ميعادك '.CairoText::time($mineAt).'.' : null)),
                        'buttons' => [...$moving, $postpone]]);
                }

                return array_merge($view, ['ahead' => $result['ahead'], 'dots' => $result['ahead'],
                    'eta' => $starts === null ? null : "الدكتور بيبدأ حوالي {$starts}",
                    'line' => $lateNote ?? ($result['number'] !== null ? "نمرتك {$result['number']}. متنزلش دلوقتي."
                        : ($mineAt !== null ? 'ميعادك '.CairoText::time($mineAt).'. متنزلش دلوقتي.' : 'متنزلش دلوقتي.')),
                    'buttons' => [$postpone], 'refresh' => 300]);
            case 'waiting':
                return array_merge($view, ['ahead' => $result['ahead'], 'dots' => $result['ahead'], 'ahead_class' => $lateNote ? 'late' : '',
                    'eta' => $eta, 'line' => $lateNote ?? 'الأرقام تقريبية وبتتغيّر مع كل كشف.', 'buttons' => [...$moving, $postpone]]);
            case 'near':
                return array_merge($view, ['ahead' => $result['ahead'], 'dots' => $result['ahead'], 'ahead_class' => 'near',
                    'eta' => $eta, 'line' => $arrived ? 'دورك قرّب.' : 'دورك قرّب، اتحرك دلوقتي.',
                    'buttons' => $arrived ? [$postpone] : [...$moving, $postpone], 'refresh' => 30]);
            case 'next':
                return array_merge($view, ['dots' => min(1, $result['ahead']), 'big' => 'إنت اللي بعده', 'big_class' => 'near',
                    'line' => $arrived ? 'خليك جنب باب الكشف.' : null,
                    'phone_line' => $arrived ? null : 'لو لسه ماوصلتش، كلّم العيادة: ',
                    'buttons' => [['postpone', 'مش هلحق', 'big o']], 'refresh' => 30]);
            case 'your_turn':
                return array_merge($view, ['big' => 'دورك دلوقتي', 'big_class' => 'go', 'line' => 'اتفضل ادخل للدكتور.', 'note' => null]);
            case 'passed':
                return array_merge($view, ['big' => 'دورك عدّى', 'phone_line' => 'تعالى دلوقتي وبلّغ الاستقبال أول ما توصل، أو اتصل: ',
                    'buttons' => [$postpone], 'note' => null]);
            case 'done':
                return array_merge($view, ['big' => 'زيارتك خلصت', 'big_class' => 'go', 'line' => 'ألف سلامة عليك.', 'note' => null,
                    'fresh' => $clinic, 'refresh' => null]);
            case 'stale':
                return array_merge($view, ['big' => 'مفيش تحديث من العيادة', 'phone_line' => 'اتصل اطمّن على دورك: ', 'note' => null,
                    'fresh' => $age > 24 * 60 ? null : self::fresh($age), 'refresh' => $age > 60 ? null : 60]);
            default:
                return array_merge($view, ['state' => 'gone', 'refresh' => null, 'fresh' => null, 'note' => null]);
        }
    }

    /** "دورك بين 7:05 و 7:25 م", "دورك حوالي 7:20 م", or nothing without a time. */
    private static function eta(array $result): ?string
    {
        if ($result['from'] === null || $result['to'] === null) {
            return null;
        }
        if ($result['from'] === $result['to']) {
            return 'دورك حوالي '.CairoText::time($result['from']);
        }
        // "بين 7:05 و 7:25 م": the first time without its م / ص when both share it.
        $from = CairoText::time($result['from']);
        $to = CairoText::time($result['to']);
        $suffix = mb_substr($to, -2);
        if (mb_substr($from, -2) === $suffix) {
            $from = mb_substr($from, 0, -2);
        }

        return "دورك بين {$from} و {$to}";
    }

    /** How fresh the clinic's numbers are, as the page says it. */
    public static function fresh(int $minutes): string
    {
        return match (true) {
            $minutes < 2 => 'اتحدّثت دلوقتي',
            $minutes === 2 => 'آخر تحديث من دقيقتين',
            $minutes <= 10 => "آخر تحديث من {$minutes} دقايق",
            default => "آخر تحديث من {$minutes} دقيقة",
        };
    }
}

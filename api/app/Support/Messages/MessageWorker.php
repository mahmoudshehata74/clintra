<?php

namespace App\Support\Messages;

use App\Http\Controllers\LinkPageController;
use App\Support\CairoText;
use App\Support\Turn\TurnCalculator;
use App\Support\Turn\TurnPage;
use Illuminate\Support\Carbon;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * One step of the messages queue (SPEC, P9 B): queue what is due through
 * messages_enqueue(), claim the oldest message that may go now through
 * messages_claim() (its own committed statement, with the confirmation
 * link's token hash), send it with no transaction open, and store the answer
 * through messages_finish(). The token itself and the phone live only in
 * this call; nothing here logs. MESSAGES_ENABLED off, or a provider that is
 * not available, sends nothing.
 *
 * The live turn (TURN.md, part 4): every 15 seconds it also reads the days
 * of the clinics with the turn's messages on (turn_candidates()), computes
 * each turn with the page's own rule and queues "دورك قرّب" for those near
 * and not arrived, "فيه تأخير" from a 15-minute delay (turn_enqueue()).
 * Before one goes it computes the turn again from the claim's fresh facts: a
 * patient no longer near is skipped (`not_near`), and so is one whose queue
 * has not moved for a while (`no_movement`: the device that runs it may be
 * the one offline); a delay brought back under
 * 15 minutes too (`not_late`), and a kind with no approved template is never
 * sent (`no_template`).
 */
class MessageWorker
{
    /** Due turns are looked for this often. */
    public const TURN_SCAN_SECONDS = 15;

    private ?Carbon $lastTurnScan = null;

    public function __construct(private readonly Http $http) {}

    /** Whether a message was claimed. */
    public function runOnce(): bool
    {
        $provider = $this->provider();
        if (! config('messages.enabled') || $provider === null || ! $provider->available() || $this->linkBase() === null) {
            return false;
        }
        $db = DB::connection('pgsql_worker');
        // The app's clock, not the database's: the rules are about Cairo hours, and tests pin the time.
        $now = now()->toIso8601String();
        $db->selectOne('SELECT messages_enqueue(?::timestamptz) AS queued', [$now]);
        if ($this->lastTurnScan === null || now()->diffInSeconds($this->lastTurnScan, true) >= self::TURN_SCAN_SECONDS) {
            $this->lastTurnScan = now();
            $this->queueTurns($db, $now);
        }
        $token = rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=');
        $claimed = json_decode((string) $db->selectOne('SELECT messages_claim(?::timestamptz, ?) AS job', [$now, hash('sha256', $token)])->job, true);
        if (! is_array($claimed)) {
            return false;
        }
        $skip = $this->turnSkip($claimed, $provider, $now);
        if ($skip !== null) {
            $db->selectOne('SELECT messages_finish(?::uuid, ?::jsonb) AS done', [$claimed['id'], json_encode(['status' => 'skipped', 'reason' => $skip])]);

            return true;
        }
        // A turn kind's link is made only now that it goes (messages_claim makes none for them).
        if (in_array($claimed['template_key'], ['turn_link', 'turn_near', 'doctor_late'], true)) {
            $db->selectOne('SELECT messages_link(?::uuid, ?) AS made', [$claimed['id'], hash('sha256', $token)]);
        }
        try {
            $result = $provider->send((string) $claimed['phone'], (string) $claimed['template_key'], $this->parameters($claimed, $token));
        } catch (Throwable) {
            $result = SendResult::failed('worker_error');
        }
        $db->selectOne('SELECT messages_finish(?::uuid, ?::jsonb) AS done', [$claimed['id'], json_encode($result->ok
            ? ['status' => 'sent', 'provider_message_id' => $result->messageId]
            : ['status' => 'failed', 'reason' => $result->reason ?? 'http'])]);

        return true;
    }

    /**
     * Queues "دورك قرّب" for every patient not arrived whose turn is near (or next), and "فيه تأخير" for every
     * one not arrived from a 15-minute delay, at the branches whose data is fresh. Each is queued once per visit
     * (turn_enqueue's own rule); what goes is decided again at the claim.
     */
    private function queueTurns(\Illuminate\Database\Connection $db, string $now): void
    {
        $groups = json_decode((string) $db->selectOne('SELECT turn_candidates(?::timestamptz) AS groups', [$now])->groups, true);
        foreach (is_array($groups) ? $groups : [] as $facts) {
            foreach ($facts['visits'] ?? [] as $index => $visit) {
                if (! in_array($visit['status'], ['booked', 'confirmed'], true)) {
                    continue;
                }
                $turn = $this->turnOf($facts, $index, $now);
                // A queue that has not moved says nothing reliable about who is near: nothing is queued until it moves.
                if (in_array($turn['state'], ['near', 'next'], true) && $turn['ahead'] <= (int) $facts['near_at'] && $turn['quiet_minutes'] === null) {
                    $db->selectOne('SELECT turn_enqueue(?::timestamptz, ?::uuid, ?) AS queued', [$now, $visit['id'], 'turn_near']);
                }
                if ($turn['late_minutes'] >= TurnPage::LATE_FROM_MINUTES && ! in_array($turn['state'], ['passed', 'stale', 'gone'], true)) {
                    $db->selectOne('SELECT turn_enqueue(?::timestamptz, ?::uuid, ?) AS queued', [$now, $visit['id'], 'doctor_late']);
                }
            }
        }
    }

    /** One visit's turn from turn_day_facts(), the patient's page's own rule. */
    private function turnOf(array $facts, int $mine, string $now): array
    {
        $visits = array_values($facts['visits'] ?? []);
        $median = $facts['history_median'] ?? null;

        return TurnCalculator::compute([
            'mode' => ($visits[$mine]['scheduled_at'] ?? null) === null ? 'queue' : 'slots',
            'now' => $now,
            'delay_minutes' => (int) ($facts['delay_minutes'] ?? 0),
            'session_start' => $facts['session_start'] ?? null,
            'history_median' => $median === null ? null : (int) floor((float) $median + 0.5),
            'history_count' => (int) ($facts['history_count'] ?? 0),
            'visits' => array_map(fn (array $visit) => ['status' => (string) $visit['status'], 'position' => (int) $visit['position'],
                'scheduled_at' => $visit['scheduled_at'] ?? null, 'arrived_at' => $visit['arrived_at'] ?? null, 'started_at' => $visit['started_at'] ?? null,
                'ended_at' => $visit['ended_at'] ?? null], $visits),
            'mine' => $mine,
            'near_at' => (int) ($facts['near_at'] ?? TurnCalculator::DEFAULT_NEAR_AT),
            'synced_at' => $facts['synced_at'] ?? '1970-01-01T00:00:00Z',
        ]);
    }

    /** Why a claimed turn message must not go after all, or null. */
    private function turnSkip(array $claimed, MessageProvider $provider, string $now): ?string
    {
        $kind = (string) $claimed['template_key'];
        if (! $provider->supports($kind)) {
            return 'no_template';
        }
        if (! in_array($kind, ['turn_near', 'doctor_late'], true) || ! is_array($claimed['turn'] ?? null)) {
            return null;
        }
        $mine = array_search($claimed['visit_id'], array_column($claimed['turn']['visits'] ?? [], 'id'), true);
        if ($mine === false) {
            return 'visit_changed';
        }
        $turn = $this->turnOf($claimed['turn'], (int) $mine, $now);
        if ($kind === 'turn_near') {
            if ($turn['quiet_minutes'] !== null) {
                return 'no_movement';
            }

            return in_array($turn['state'], ['near', 'next'], true) && $turn['ahead'] <= (int) $claimed['turn']['near_at'] ? null : 'not_near';
        }

        return $turn['late_minutes'] >= TurnPage::LATE_FROM_MINUTES ? null : 'not_late';
    }

    /**
     * The approved templates' body parameters, in order. Never the patient's
     * name. The confirmation and the reminder: the clinic, the day, the time,
     * the doctor, the clinic's phone and the link. The turn's link: the
     * clinic, the doctor, the time (or "نمرتك 7"), the clinic's phone and the
     * link. "دورك قرّب": the clinic, the doctor, how many are ahead, about when
     * (or "قريب" without a time), the link and the clinic's phone. "فيه
     * تأخير": the clinic, the doctor, the delay, about when, and the link.
     *
     * @return list<string>
     */
    private function parameters(array $claimed, string $token): array
    {
        $link = $this->linkBase().'/r/'.$token;
        $phone = LinkPageController::phone($claimed['clinic_phone'] ?? null) ?? '—';
        $time = CairoText::time($claimed['scheduled_at'] ?? null) ?? 'نمرتك '.((int) ($claimed['position'] ?? 0));
        switch ($claimed['template_key']) {
            case 'turn_link':
                $turnLinkTime = CairoText::afterMidnightTime($claimed['scheduled_at'] ?? null) ?? $time;

                return [(string) ($claimed['clinic_name'] ?? ''), (string) ($claimed['doctor_name'] ?? ''), $turnLinkTime, $phone, $link];
            case 'turn_near':
            case 'doctor_late':
                $mine = (int) array_search($claimed['visit_id'], array_column($claimed['turn']['visits'] ?? [], 'id'), true);
                $turn = $this->turnOf($claimed['turn'], $mine, now()->toIso8601String());
                // As the patient's page says it: one time, a range, or "قريب" without a time.
                $about = match (true) {
                    $turn['from'] === null || $turn['to'] === null => 'قريب',
                    $turn['from'] === $turn['to'] => 'حوالي '.CairoText::time($turn['from']),
                    default => 'بين '.mb_substr((string) CairoText::time($turn['from']), 0, -2).' و '.CairoText::time($turn['to']),
                };

                return $claimed['template_key'] === 'turn_near'
                    ? [(string) ($claimed['clinic_name'] ?? ''), (string) ($claimed['doctor_name'] ?? ''), (string) $turn['ahead'], $about, $link, $phone]
                    : [(string) ($claimed['clinic_name'] ?? ''), (string) ($claimed['doctor_name'] ?? ''), (string) $turn['late_minutes'], $about, $link];
        }

        // A queue visit's time is its number ("نمرتك 7"), as the device's {{time}} reads it. After midnight the day is
        // the real date and the time says which night (CairoText::visitDayAndTime), so nobody comes a day late.
        [$day, $visitTime] = CairoText::visitDayAndTime((string) $claimed['visit_date'], $claimed['scheduled_at'] ?? null);

        return [(string) ($claimed['clinic_name'] ?? ''), $day, $visitTime ?? $time,
            (string) ($claimed['doctor_name'] ?? ''), $phone, $link];
    }

    private function linkBase(): ?string
    {
        $base = rtrim(trim((string) config('messages.link_base')), '/');

        return preg_match('~^https://[^\s/]+$~', $base) === 1 ? $base : null;
    }

    private function provider(): ?MessageProvider
    {
        return match (config('messages.provider')) {
            // The deterministic provider never sends for a real clinic.
            'fake' => app()->environment('local', 'testing') ? new FakeMessageProvider : null,
            'whatsapp_cloud' => new WhatsAppCloudProvider($this->http, config('messages.whatsapp.version'),
                config('messages.whatsapp.phone_number_id'), config('messages.whatsapp.token'),
                (array) config('messages.whatsapp.templates'), (string) config('messages.whatsapp.language')),
            default => null,
        };
    }
}

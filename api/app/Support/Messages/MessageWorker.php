<?php

namespace App\Support\Messages;

use App\Http\Controllers\LinkPageController;
use App\Support\CairoText;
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
 */
class MessageWorker
{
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
        $token = rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=');
        $claimed = json_decode((string) $db->selectOne('SELECT messages_claim(?::timestamptz, ?) AS job', [$now, hash('sha256', $token)])->job, true);
        if (! is_array($claimed)) {
            return false;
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
     * The approved templates' body parameters, in order: the clinic, the day,
     * the time, the doctor, the clinic's phone and the confirmation link.
     * Never the patient's name.
     *
     * @return list<string>
     */
    private function parameters(array $claimed, string $token): array
    {
        return [
            (string) ($claimed['clinic_name'] ?? ''),
            CairoText::day((string) $claimed['visit_date']),
            CairoText::time($claimed['scheduled_at'] ?? null) ?? '—',
            (string) ($claimed['doctor_name'] ?? ''),
            LinkPageController::phone($claimed['clinic_phone'] ?? null) ?? '—',
            $this->linkBase().'/r/'.$token,
        ];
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

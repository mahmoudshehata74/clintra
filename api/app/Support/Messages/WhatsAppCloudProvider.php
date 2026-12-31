<?php

namespace App\Support\Messages;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as Http;

/**
 * The WhatsApp Cloud API through Laravel's HTTP client, no SDK, written from
 * Meta's current pages (read for P9, December 2026):
 * - https://developers.facebook.com/documentation/business-messaging/whatsapp/reference/whatsapp-business-phone-number/message-api.md
 *   and https://developers.facebook.com/docs/whatsapp/cloud-api/reference/messages: `POST
 *   https://graph.facebook.com/{Version}/{Phone-Number-ID}/messages` with
 *   `Authorization: Bearer <token>`; the success response's `messages[0].id`.
 * - https://developers.facebook.com/documentation/business-messaging/whatsapp/templates/overview:
 *   a template send is `{messaging_product: "whatsapp", recipient_type:
 *   "individual", to, type: "template", template: {name, language: {code},
 *   components: [{type: "body", parameters: [...]}]}}`.
 * The confirmation link goes in as a body parameter (no URL button, whose
 * parameter shape those pages did not show). Graph version, phone number
 * id, token and the approved template names are config; without any of them
 * it reports itself unavailable and sends nothing. Nothing here logs.
 */
final class WhatsAppCloudProvider implements MessageProvider
{
    /** @param  array{booking_confirmation?: ?string, appointment_reminder?: ?string, turn_link?: ?string, turn_near?: ?string, doctor_late?: ?string}  $templates */
    public function __construct(
        private readonly Http $http,
        private readonly ?string $version,
        private readonly ?string $phoneNumberId,
        private readonly ?string $token,
        private readonly array $templates,
        private readonly string $language = 'ar',
        private readonly int $timeoutSeconds = 20,
    ) {}

    public function available(): bool
    {
        // The connection only: each kind is sent only with its own approved template (supports()), so one missing stops
        // that kind and no other.
        foreach ([$this->version, $this->phoneNumberId, $this->token] as $value) {
            if (! is_string($value) || $value === '') {
                return false;
            }
        }

        return true;
    }

    public function supports(string $kind): bool
    {
        return is_string($this->templates[$kind] ?? null) && $this->templates[$kind] !== '';
    }

    public function send(string $to, string $kind, array $parameters): SendResult
    {
        if (! $this->available() || ! $this->supports($kind)) {
            return SendResult::failed('unavailable');
        }
        try {
            $response = $this->http->withToken((string) $this->token)->timeout($this->timeoutSeconds)
                ->post("https://graph.facebook.com/{$this->version}/{$this->phoneNumberId}/messages", [
                    'messaging_product' => 'whatsapp',
                    'recipient_type' => 'individual',
                    'to' => $to,
                    'type' => 'template',
                    'template' => [
                        'name' => $this->templates[$kind],
                        'language' => ['code' => $this->language],
                        'components' => [[
                            'type' => 'body',
                            'parameters' => array_map(fn (string $text) => ['type' => 'text', 'text' => $text], $parameters),
                        ]],
                    ],
                ]);
        } catch (ConnectionException) {
            return SendResult::failed('timeout');
        }
        if ($response->status() === 429) {
            return SendResult::failed('rate_limited');
        }
        if ($response->status() >= 500) {
            return SendResult::failed('server');
        }
        if (! $response->successful()) {
            return SendResult::failed('http');
        }
        $id = $response->json('messages.0.id');

        return is_string($id) && $id !== '' ? new SendResult(true, $id) : SendResult::failed('unknown');
    }
}

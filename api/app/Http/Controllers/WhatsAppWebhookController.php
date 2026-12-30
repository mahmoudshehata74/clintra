<?php

namespace App\Http\Controllers;

use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * The WhatsApp Cloud API webhook (SPEC, P9 B), from Meta's pages
 * (https://developers.facebook.com/docs/graph-api/webhooks/getting-started,
 * https://developers.facebook.com/docs/whatsapp/cloud-api/webhooks/components):
 *
 * - GET: the verification handshake. With `hub.mode=subscribe` and the
 *   configured `hub.verify_token`, answers `hub.challenge` as it came.
 * - POST: an event notification, signed in `X-Hub-Signature-256` as
 *   `sha256=<HMAC-SHA256 of the raw body with the app secret>`, compared in
 *   constant time; then stored at once through messages_webhook() (statuses,
 *   button replies, "وقف") and answered 200. Applying is idempotent: a status
 *   only moves forward, a reply is one answer per message id.
 *
 * Without the configuration nothing is accepted. Nothing here logs the body,
 * a phone or the secret.
 */
class WhatsAppWebhookController extends Controller
{
    public function verify(Request $request): Response
    {
        $token = config('messages.whatsapp.verify_token');
        $given = $request->query('hub_verify_token', $request->query('hub.verify_token'));
        $challenge = $request->query('hub_challenge', $request->query('hub.challenge'));
        if (! is_string($token) || $token === '' || $request->query('hub_mode', $request->query('hub.mode')) !== 'subscribe'
            || ! is_string($given) || ! hash_equals($token, $given) || ! is_string($challenge) || preg_match('/^[0-9A-Za-z_-]{1,128}$/', $challenge) !== 1) {
            return response('', Response::HTTP_FORBIDDEN);
        }

        return response($challenge, Response::HTTP_OK, ['Content-Type' => 'text/plain']);
    }

    public function receive(Request $request): JsonResponse
    {
        $secret = config('messages.whatsapp.app_secret');
        $body = $request->getContent();
        $signature = (string) $request->header('X-Hub-Signature-256', '');
        if (! is_string($secret) || $secret === '' || ! str_starts_with($signature, 'sha256=')
            || ! hash_equals(hash_hmac('sha256', $body, $secret), substr($signature, 7))) {
            return response()->json(['error' => 'signature'], Response::HTTP_FORBIDDEN);
        }
        $payload = json_decode($body, true);
        if (is_array($payload)) {
            try {
                DB::selectOne('SELECT messages_webhook(?::jsonb) AS applied', [json_encode($payload, JSON_UNESCAPED_UNICODE)]);
            } catch (QueryException $e) {
                // Never with its bindings: they hold the senders' phones and texts. Meta is still answered 200.
                report(new \RuntimeException('The WhatsApp webhook could not be applied (SQLSTATE '.$e->getCode().').'));
            }
        }

        return response()->json(['ok' => true]);
    }
}

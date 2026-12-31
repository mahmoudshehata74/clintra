<?php

namespace App\Support\Messages;

/**
 * Who sends an automatic message (SPEC, P9 B): `fake` (tests, local) or
 * `whatsapp_cloud`. A provider never logs, and never throws with the phone
 * or the text in its message.
 */
interface MessageProvider
{
    /** Whether it can send at all (its configuration complete); unavailable, nothing is sent. */
    public function available(): bool;

    /** Whether it has an approved template for this kind: a kind without one is skipped, the others still go. */
    public function supports(string $kind): bool;

    /**
     * Sends one approved template.
     *
     * @param  string  $to  E.164
     * @param  'booking_confirmation'|'appointment_reminder'|'turn_link'|'turn_near'|'doctor_late'  $kind
     * @param  list<string>  $parameters  the template's body parameters, in order
     */
    public function send(string $to, string $kind, array $parameters): SendResult;
}

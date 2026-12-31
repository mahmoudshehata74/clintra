<?php

/*
 * Automatic messages (SPEC, P9 B). Off for every clinic until the owner of
 * Clintra turns a clinic on from the panel; MESSAGES_ENABLED is the kill
 * switch over all of them. The provider's token and app secret are read
 * only by the worker and the webhook, from the API's own env file; without
 * the configuration the provider reports itself unavailable. `fake` sends
 * only in a local or testing environment.
 */
return [
    'enabled' => (bool) env('MESSAGES_ENABLED', false),
    'provider' => env('MESSAGES_PROVIDER'),
    /* The web app's public address, under which /r/{token} confirmation links are made. */
    'link_base' => env('MESSAGES_LINK_BASE'),
    'whatsapp' => [
        'version' => env('WHATSAPP_GRAPH_VERSION'),
        'phone_number_id' => env('WHATSAPP_PHONE_NUMBER_ID'),
        'token' => env('WHATSAPP_TOKEN'),
        'app_secret' => env('WHATSAPP_APP_SECRET'),
        'verify_token' => env('WHATSAPP_VERIFY_TOKEN'),
        'language' => env('WHATSAPP_TEMPLATE_LANGUAGE', 'ar'),
        'templates' => [
            'booking_confirmation' => env('WHATSAPP_TEMPLATE_CONFIRMATION'),
            'appointment_reminder' => env('WHATSAPP_TEMPLATE_REMINDER'),
            // The live turn's (TURN.md part 4): a kind without its template is never sent, the others are.
            'turn_link' => env('WHATSAPP_TEMPLATE_TURN_LINK'),
            'turn_near' => env('WHATSAPP_TEMPLATE_TURN_NEAR'),
            'doctor_late' => env('WHATSAPP_TEMPLATE_DOCTOR_LATE'),
        ],
    ],
];

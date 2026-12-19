<?php

/*
 * Per-person identity (docs/design-identity-permissions.md). Passwords are
 * Argon2id with RFC 9106's second recommended option at one lane: 64 MiB,
 * 3 passes. Only the test suite lowers them (phpunit.xml), as it lowers
 * BCRYPT_ROUNDS.
 */
return [
    'argon' => [
        'memory_cost' => (int) env('IDENTITY_ARGON_MEMORY_KIB', 65536),
        'time_cost' => (int) env('IDENTITY_ARGON_TIME_COST', 3),
        'threads' => 1,
    ],

    /*
     * Requests per minute, across every caller, that reach the database on
     * the two unauthenticated code endpoints. Requests already refused by the
     * per-address or per-code limits do not count. Codes carry ~79 bits, so
     * this cap bounds load, not guessing.
     */
    'global_attempts_per_minute' => [
        'registration' => (int) env('REGISTRATION_GLOBAL_PER_MINUTE', 60),
        'support_exchange' => (int) env('SUPPORT_EXCHANGE_GLOBAL_PER_MINUTE', 60),
    ],
];

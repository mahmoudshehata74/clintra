<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Spent request-proof nonces (App\Support\Identity\ProofNonces), outside the
 * cache, whose rows `cache:clear` and eviction remove. Rows hold a device or
 * credential id and a random nonce, no clinic data, and are written before
 * any membership is proven, so the table has no row level security, like
 * `cache`. clintra_app may spend a nonce (insert it, or renew an expired
 * one); only clintra_owner, the scheduler's role, deletes.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE proof_nonces (
                scope      text        NOT NULL CHECK (scope ~ '^(device|person)-nonce:[0-9a-f-]{36}$'),
                nonce      text        NOT NULL CHECK (nonce ~ '^[A-Za-z0-9_-]{22}$'),
                expires_at timestamptz NOT NULL,
                PRIMARY KEY (scope, nonce)
            );
            CREATE INDEX proof_nonces_expires_at ON proof_nonces (expires_at);

            REVOKE ALL ON proof_nonces FROM PUBLIC;
            REVOKE ALL ON proof_nonces FROM clintra_app;
            GRANT SELECT, INSERT ON proof_nonces TO clintra_app;
            GRANT UPDATE (expires_at) ON proof_nonces TO clintra_app;
            SQL);
    }

    public function down(): void
    {
        DB::statement('DROP TABLE proof_nonces');
    }
};

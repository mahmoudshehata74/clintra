<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * auth_identity_rollout: a week past the automatic deadline (30 days after
 * the first owner password) only the owner's own readiness holds enforcement
 * back. An unnamed member or an unbound device, which any legacy token can
 * add, no longer keeps an organization unenforced: the device then needs a
 * password sign-in, and the member a username from the owner. The owner's
 * manual activation still requires everyone to be ready.
 */
return new class extends Migration
{
    private const BEFORE = "IF v_action = 'status' OR v_enforced_at IS NOT NULL OR NOT v_ready";

    private const AFTER = "IF v_action = 'status' OR v_enforced_at IS NOT NULL\n"
        ."                        OR NOT (v_ready OR (v_action = 'automatic' AND v_owner_ready\n"
        ."                                            AND v_now >= v_auto_at + interval '168 hours'))";

    public function up(): void
    {
        $this->patch('public.auth_identity_rollout(jsonb)', [self::BEFORE => self::AFTER]);
    }

    public function down(): void
    {
        $this->patch('public.auth_identity_rollout(jsonb)', [self::AFTER => self::BEFORE]);
    }

    /** Replaces each text exactly once in the function's definition and re-creates it (owner and grants are kept). */
    private function patch(string $signature, array $changes): void
    {
        $definition = DB::selectOne('SELECT pg_get_functiondef(?::regprocedure) AS body', [$signature])->body;
        foreach ($changes as $before => $after) {
            $count = 0;
            $definition = str_replace($before, $after, $definition, $count);
            if ($count !== 1) {
                throw new RuntimeException("{$signature}: expected text found {$count} times, not once: ".strtok($before, "\n"));
            }
        }
        DB::unprepared($definition);
    }
};

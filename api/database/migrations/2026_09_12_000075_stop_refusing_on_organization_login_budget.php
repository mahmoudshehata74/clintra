<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * auth_login_begin no longer refuses a whole organization after 100 failed
 * attempts in a day: one device could lock every other device of the clinic
 * out. The per-person (5 in 15 minutes) and per-device (20 in an hour) limits
 * are unchanged; the API counts the organization's failures and reports them
 * (App\Support\Identity\LoginFailures).
 */
return new class extends Migration
{
    private const COMMENT_BEFORE = <<<'SQL'
        -- or not), per device, per organization. An attempt is failed
        SQL;

    private const COMMENT_AFTER = <<<'SQL'
        -- or not) and per device. An attempt is failed
        SQL;

    private const BUDGET_BEFORE = "AND NOT succeeded AND at > now() - interval '1 hour') >= 20\n"
        ."            OR (SELECT count(*) FROM login_attempts\n"
        ."                WHERE org_id = v_org_id\n"
        ."                  AND NOT succeeded AND at > now() - interval '24 hours') >= 100 THEN";

    private const BUDGET_AFTER = "AND NOT succeeded AND at > now() - interval '1 hour') >= 20 THEN";

    public function up(): void
    {
        $this->patch('public.auth_login_begin(jsonb)', [
            self::COMMENT_BEFORE => self::COMMENT_AFTER, self::BUDGET_BEFORE => self::BUDGET_AFTER,
        ]);
    }

    public function down(): void
    {
        $this->patch('public.auth_login_begin(jsonb)', [
            self::BUDGET_AFTER => self::BUDGET_BEFORE, self::COMMENT_AFTER => self::COMMENT_BEFORE,
        ]);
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

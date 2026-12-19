<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The auth functions that take the device id from the server accept only a
 * device of the caller's own organization: auth_login_begin reads it inside
 * current_org(), auth_login_complete refuses an attempt of another
 * organization, and auth_recover_owner needs the device and the calling
 * membership in the recovery code's organization (current_org() is null for
 * a disabled clinic, whose recovery still answers with the suspension).
 */
return new class extends Migration
{
    private const BEGIN_BEFORE = "WHERE id = (p->>'device_id')::uuid AND revoked_at IS NULL;";

    private const BEGIN_AFTER = "WHERE id = (p->>'device_id')::uuid AND revoked_at IS NULL AND org_id = current_org();";

    private const COMPLETE_BEFORE = 'IF v_org_id IS NULL OR v_member.id IS NULL';

    private const COMPLETE_AFTER = "IF v_org_id IS NULL OR v_member.id IS NULL OR v_org_id IS DISTINCT FROM current_org()";

    private const RECOVER_BEFORE = "FROM device WHERE id = (p->>'device_id')::uuid AND org_id = v_code.org_id AND revoked_at IS NULL;";

    private const RECOVER_AFTER = "FROM device WHERE id = (p->>'device_id')::uuid AND org_id = v_code.org_id AND revoked_at IS NULL\n"
        .'          AND EXISTS (SELECT 1 FROM memberships m WHERE m.id = current_membership() AND m.org_id = v_code.org_id);';

    public function up(): void
    {
        $this->patch('public.auth_login_begin(jsonb)', [self::BEGIN_BEFORE => self::BEGIN_AFTER]);
        $this->patch('public.auth_login_complete(jsonb)', [self::COMPLETE_BEFORE => self::COMPLETE_AFTER]);
        $this->patch('public.auth_recover_owner(jsonb)', [self::RECOVER_BEFORE => self::RECOVER_AFTER]);
    }

    public function down(): void
    {
        $this->patch('public.auth_recover_owner(jsonb)', [self::RECOVER_AFTER => self::RECOVER_BEFORE]);
        $this->patch('public.auth_login_complete(jsonb)', [self::COMPLETE_AFTER => self::COMPLETE_BEFORE]);
        $this->patch('public.auth_login_begin(jsonb)', [self::BEGIN_AFTER => self::BEGIN_BEFORE]);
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

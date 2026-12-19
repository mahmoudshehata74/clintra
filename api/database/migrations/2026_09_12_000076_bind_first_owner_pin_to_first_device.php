<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * set_initial_owner_pin takes the calling device's id (from its token, by the
 * server) and accepts only the live clinic device that registered with the
 * clinic's earliest used device code: the provisioning code, or the next one
 * when that one expired unused. Any other device gets the same refusal as a
 * member who is not the owner. clintra_auth gains the three columns this reads
 * (SELECT only).
 */
return new class extends Migration
{
    private const KEYS_BEFORE = "ARRAY['audit_id','pin_hash','pin_salt']";

    private const KEYS_AFTER = "ARRAY['audit_id','device_id','pin_hash','pin_salt']";

    private const WRITE_BEFORE = "        UPDATE memberships SET pin_hash=p->>'pin_hash',pin_salt=p->>'pin_salt'\n";

    private const WRITE_AFTER = <<<'SQL'
        IF jsonb_typeof(p->'device_id') IS DISTINCT FROM 'string'
            OR coalesce(p->>'device_id' ~* v_uuid,false)=false THEN
            RAISE EXCEPTION 'set_initial_owner_pin: invalid payload' USING ERRCODE='22023';
        END IF;
        -- Only the live device that used the clinic's earliest used device code.
        IF (p->>'device_id')::uuid IS DISTINCT FROM (
                SELECT c.used_by_device_id FROM activation_codes c
                WHERE c.org_id=v_org AND c.purpose='device' AND c.used_by_device_id IS NOT NULL
                ORDER BY c.created_at, c.id LIMIT 1)
            OR NOT EXISTS (SELECT 1 FROM device d WHERE d.id=(p->>'device_id')::uuid AND d.org_id=v_org
                AND d.kind='clinic' AND d.revoked_at IS NULL) THEN
            RAISE EXCEPTION 'set_initial_owner_pin: unavailable' USING ERRCODE='CL403';
        END IF;

SQL.self::WRITE_BEFORE;

    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            GRANT SELECT (created_at, used_by_device_id) ON activation_codes TO clintra_auth;
            GRANT SELECT (kind) ON device TO clintra_auth;
            SQL);
        $this->patch('public.set_initial_owner_pin(jsonb)', [
            self::KEYS_BEFORE => self::KEYS_AFTER, self::WRITE_BEFORE => self::WRITE_AFTER,
        ]);
    }

    public function down(): void
    {
        $this->patch('public.set_initial_owner_pin(jsonb)', [
            self::WRITE_AFTER => self::WRITE_BEFORE, self::KEYS_AFTER => self::KEYS_BEFORE,
        ]);
        DB::unprepared(<<<'SQL'
            REVOKE SELECT (kind) ON device FROM clintra_auth;
            REVOKE SELECT (created_at, used_by_device_id) ON activation_codes FROM clintra_auth;
            SQL);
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

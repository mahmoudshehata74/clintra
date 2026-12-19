<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * device_bound_key(device): the bound public key of a live device of the
 * calling membership's own organization, or null. The device row itself is
 * unreadable while the organization is disabled (current_org() is null), and
 * owner recovery, the one route that still answers then, must check the
 * device proof like every other identity route. clintra_rls already reads
 * both tables; nothing else is granted.
 */
return new class extends Migration
{
    public function up(): void
    {
        // migrate:fresh keeps functions, so a replay finds this one already there.
        DB::unprepared(<<<'SQL'
            DROP FUNCTION IF EXISTS device_bound_key(uuid);
            GRANT CREATE ON SCHEMA public TO clintra_rls;
            SET LOCAL ROLE clintra_rls;
            CREATE FUNCTION device_bound_key(p_device uuid) RETURNS jsonb
                LANGUAGE sql STABLE SECURITY DEFINER
                SET search_path = public, pg_temp
            AS $$
                SELECT d.public_key FROM device d
                WHERE d.id = p_device AND d.revoked_at IS NULL
                  AND d.org_id = (SELECT m.org_id FROM memberships m WHERE m.id = current_membership());
            $$;
            REVOKE EXECUTE ON FUNCTION device_bound_key(uuid) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION device_bound_key(uuid) TO clintra_app;
            RESET ROLE;
            REVOKE CREATE ON SCHEMA public FROM clintra_rls;
            SQL);
    }

    public function down(): void
    {
        DB::statement('DROP FUNCTION device_bound_key(uuid)');
    }
};

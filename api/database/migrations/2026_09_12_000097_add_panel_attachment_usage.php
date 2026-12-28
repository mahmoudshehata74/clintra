<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Database\Migrations\Migration;

/**
 * The panel's clinic page shows how much of its attachment quota a clinic
 * uses (docs/design-phase-2-4.md, P7): platform.admin_org_attachment_usage,
 * owned by clintra_admin_stats like the clinic figures (000060). It sums the
 * recorded sizes of the clinic's attachments whose file is stored — never
 * reading a byte of a file — and answers nothing to a session that is not
 * signed in.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            DROP FUNCTION IF EXISTS platform.admin_org_attachment_usage(uuid, uuid);
            GRANT SELECT (id, org_id, size_bytes) ON attachments TO clintra_admin_stats;
            GRANT SELECT (attachment_id, org_id) ON attachment_files TO clintra_admin_stats;
            GRANT CREATE ON SCHEMA platform TO clintra_admin_stats;
            SET ROLE clintra_admin_stats;

            CREATE FUNCTION platform.admin_org_attachment_usage(p_session uuid, p_org uuid) RETURNS jsonb
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, platform, pg_temp AS $$
            DECLARE
                v_state jsonb := platform.admin_session_actor(p_session, NULL, false);
            BEGIN
                IF v_state->>'reason' IS NOT NULL OR p_org IS NULL THEN
                    RETURN jsonb_build_object('ok', false);
                END IF;
                RETURN jsonb_build_object('ok', true, 'used_bytes', (
                    SELECT coalesce(sum(a.size_bytes), 0)::bigint FROM attachments a
                    JOIN attachment_files f ON f.attachment_id = a.id AND f.org_id = a.org_id
                    WHERE a.org_id = p_org
                ));
            END;
            $$;

            RESET ROLE;
            REVOKE CREATE ON SCHEMA platform FROM clintra_admin_stats;
            REVOKE EXECUTE ON FUNCTION platform.admin_org_attachment_usage(uuid, uuid) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION platform.admin_org_attachment_usage(uuid, uuid) TO clintra_admin_app;
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP FUNCTION IF EXISTS platform.admin_org_attachment_usage(uuid, uuid);
            REVOKE SELECT (attachment_id, org_id) ON attachment_files FROM clintra_admin_stats;
            REVOKE SELECT (id, org_id, size_bytes) ON attachments FROM clintra_admin_stats;
        SQL);
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * link_respond() writes nothing when the answer is the same as the latest
 * one: a patient who taps "هاجي" twice, or a page posted again on reload,
 * made a new response and ledger row each time. The latest answer is read
 * again under the clinic's sync lock, so two posts at once write one row.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->replace(<<<'SQL'
                SELECT id, org_id, visit_id, created_by INTO v_link FROM visit_links WHERE token_hash = p_token_hash;
                -- The clinic's sync sequence lock, as every ledger writer takes it: a pull never passes a push still open.
                PERFORM pg_advisory_xact_lock(hashtextextended('sync_seq:' || v_link.org_id::text, 0));
                -- The same answer as the latest one (read again under the lock) changes nothing.
                SELECT r.response INTO v_latest FROM visit_responses r JOIN visits v ON v.id = r.visit_id
                    WHERE r.visit_id = v_link.visit_id AND r.created_at >= v.created_at ORDER BY r.created_at DESC, r.id DESC LIMIT 1;
                IF v_latest IS NOT DISTINCT FROM p_response THEN
                    RETURN v_page || jsonb_build_object('response', p_response);
                END IF;
            SQL, 'v_latest text;');
    }

    public function down(): void
    {
        $this->replace(<<<'SQL'
                SELECT id, org_id, visit_id, created_by INTO v_link FROM visit_links WHERE token_hash = p_token_hash;
                -- The clinic's sync sequence lock, as every ledger writer takes it: a pull never passes a push still open.
                PERFORM pg_advisory_xact_lock(hashtextextended('sync_seq:' || v_link.org_id::text, 0));
            SQL, '');
    }

    private function replace(string $before, string $declare): void
    {
        DB::unprepared(<<<SQL
            GRANT CREATE ON SCHEMA public TO clintra_jobs;
            SET ROLE clintra_jobs;
            CREATE OR REPLACE FUNCTION link_respond(p_token_hash text, p_response text) RETURNS jsonb
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS \$\$
            DECLARE v_page jsonb := link_page(p_token_hash); v_link record; v_id uuid := gen_random_uuid(); v_now timestamptz := now(); {$declare}
            BEGIN
                IF v_page->>'state' <> 'ok' THEN RETURN v_page; END IF;
                IF p_response IS NULL OR p_response NOT IN ('coming', 'postpone') THEN
                    RETURN v_page || jsonb_build_object('invalid', true);
                END IF;
            {$before}
                INSERT INTO visit_responses (id, org_id, visit_id, link_id, response, created_at)
                VALUES (v_id, v_link.org_id, v_link.visit_id, v_link.id, p_response, v_now);
                INSERT INTO sync_ledger (op_id, org_id, entity, entity_id, rev, actor_membership_id, device_id, applied_at, client_created_at)
                VALUES (gen_random_uuid(), v_link.org_id, 'visit_responses', v_id, 1, v_link.created_by, NULL, v_now, v_now);
                RETURN v_page || jsonb_build_object('response', p_response);
            END;
            \$\$;
            RESET ROLE;
            REVOKE CREATE ON SCHEMA public FROM clintra_jobs;
            SQL);
    }
};

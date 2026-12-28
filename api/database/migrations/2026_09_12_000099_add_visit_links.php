<?php

use App\Support\Migrations\EnablesRowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The confirmation link in a message (SPEC, P9 A; screen 31).
 *
 * - `visit_links` (synced): the device makes a 128-bit token when it opens
 *   the message and stores only its sha256 here; the token is only in the
 *   text handed to WhatsApp. A link ends with its visit's day. Org-wide RLS,
 *   like the patient; clintra_app inserts and never changes one.
 * - `visit_responses` (pull-only, server-written): "هاجي" / "عايز أأجّل",
 *   from the link page or a WhatsApp button reply; the latest answer wins.
 *   clintra_app may only read them.
 * - `patients.messages_opt_out`: set by the front desk (or a "وقف" reply);
 *   stops automatic messages.
 * - `link_page(token_hash)` and `link_respond(token_hash, response)`, owned
 *   by clintra_jobs (BYPASSRLS, so each finds the link without a clinic
 *   context) and executed by clintra_app for the public page: the page shows
 *   the clinic, the branch and its phone, the day and the time, never the patient,
 *   the doctor's specialty, the service or a reason. A link that is unknown,
 *   expired, or whose visit passed, was cancelled or moved reads as gone,
 *   with the clinic's phone when known. Opening the page writes nothing; an
 *   answer writes a response and a null-device ledger row.
 */
return new class extends Migration
{
    use EnablesRowLevelSecurity;

    /** No column of a link changes (SyncedFixedColumnsTest reads this list). */
    public const WRITABLE = [];

    /** The patient columns a device changes, added here (SyncedFixedColumnsTest). */
    public const PATIENT_WRITABLE = ['messages_opt_out'];

    public function up(): void
    {
        DB::statement('DROP FUNCTION IF EXISTS link_page(text)');
        DB::statement('DROP FUNCTION IF EXISTS link_respond(text, text)');

        DB::unprepared(<<<'SQL'
            CREATE TABLE visit_links (
                id uuid PRIMARY KEY,
                org_id uuid NOT NULL REFERENCES organizations (id) ON DELETE RESTRICT,
                visit_id uuid NOT NULL,
                token_hash text NOT NULL,
                expires_at timestamptz NOT NULL,
                created_by uuid NOT NULL,
                created_at timestamptz NOT NULL,
                rev integer NOT NULL DEFAULT 1,
                CONSTRAINT visit_links_id_org_id_unique UNIQUE (id, org_id),
                CONSTRAINT visit_links_token_hash_unique UNIQUE (token_hash),
                CONSTRAINT visit_links_visit_id_foreign FOREIGN KEY (visit_id, org_id) REFERENCES visits (id, org_id) ON DELETE RESTRICT,
                CONSTRAINT visit_links_created_by_foreign FOREIGN KEY (created_by, org_id) REFERENCES memberships (id, org_id) ON DELETE RESTRICT,
                CONSTRAINT visit_links_token_hash_check CHECK (token_hash ~ '^[0-9a-f]{64}$')
            );
            CREATE INDEX visit_links_org_id_index ON visit_links (org_id);
            CREATE INDEX visit_links_visit_id_index ON visit_links (visit_id);
            CREATE INDEX visit_links_created_by_index ON visit_links (created_by);
            CREATE TRIGGER visit_links_enforce_rev BEFORE INSERT OR UPDATE ON visit_links
                FOR EACH ROW EXECUTE FUNCTION enforce_row_rev();

            CREATE TABLE visit_responses (
                id uuid PRIMARY KEY,
                org_id uuid NOT NULL REFERENCES organizations (id) ON DELETE RESTRICT,
                visit_id uuid NOT NULL,
                link_id uuid NULL,
                response text NOT NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                rev integer NOT NULL DEFAULT 1,
                CONSTRAINT visit_responses_visit_id_foreign FOREIGN KEY (visit_id, org_id) REFERENCES visits (id, org_id) ON DELETE RESTRICT,
                CONSTRAINT visit_responses_link_id_foreign FOREIGN KEY (link_id, org_id) REFERENCES visit_links (id, org_id) ON DELETE RESTRICT,
                CONSTRAINT visit_responses_response_check CHECK (response IN ('coming', 'postpone'))
            );
            CREATE INDEX visit_responses_org_id_index ON visit_responses (org_id);
            CREATE INDEX visit_responses_visit_id_index ON visit_responses (visit_id);
            CREATE INDEX visit_responses_link_id_index ON visit_responses (link_id);
            CREATE TRIGGER visit_responses_enforce_rev BEFORE INSERT OR UPDATE ON visit_responses
                FOR EACH ROW EXECUTE FUNCTION enforce_row_rev();

            ALTER TABLE patients ADD COLUMN messages_opt_out boolean NOT NULL DEFAULT false;
            SQL);

        foreach (['visit_links', 'visit_responses'] as $table) {
            $this->enableRowLevelSecurity($table);
            DB::statement("CREATE POLICY {$table}_scope ON {$table} USING (org_id = current_org()) WITH CHECK (org_id = current_org())");
        }
        DB::statement('REVOKE UPDATE, DELETE ON visit_links FROM clintra_app');
        DB::statement('REVOKE INSERT, UPDATE, DELETE ON visit_responses FROM clintra_app');
        DB::statement('GRANT UPDATE ('.implode(', ', self::PATIENT_WRITABLE).') ON patients TO clintra_app');

        DB::unprepared(<<<'SQL'
            GRANT SELECT (id, org_id, visit_id, token_hash, expires_at, created_by, created_at) ON visit_links TO clintra_jobs;
            GRANT SELECT (id, org_id, location_id, status, visit_date, scheduled_at, created_at) ON visits TO clintra_jobs;
            GRANT SELECT (id, name) ON organizations TO clintra_jobs;
            GRANT SELECT (id, name, phone) ON locations TO clintra_jobs;
            GRANT SELECT (id, visit_id, response, created_at), INSERT (id, org_id, visit_id, link_id, response, created_at)
                ON visit_responses TO clintra_jobs;
            GRANT INSERT (op_id, org_id, entity, entity_id, rev, actor_membership_id, device_id, applied_at, client_created_at)
                ON sync_ledger TO clintra_jobs;
            GRANT CREATE ON SCHEMA public TO clintra_jobs;
            SET ROLE clintra_jobs;

            -- The page's facts for a token's hash: ok with the clinic, the branch phone, the day, the time and the latest
            -- answer; or gone, with the clinic's phone when the link is known. Reads only.
            CREATE FUNCTION link_page(p_token_hash text) RETURNS jsonb
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
            DECLARE v_link record; v_visit record; v_clinic text; v_branch text; v_phone text; v_latest text;
            BEGIN
                IF p_token_hash IS NULL OR p_token_hash !~ '^[0-9a-f]{64}$' THEN
                    RETURN jsonb_build_object('state', 'gone');
                END IF;
                SELECT id, org_id, visit_id, expires_at, created_at INTO v_link FROM visit_links WHERE token_hash = p_token_hash;
                IF NOT FOUND THEN RETURN jsonb_build_object('state', 'gone'); END IF;
                SELECT id, location_id, status, visit_date, scheduled_at, created_at INTO v_visit FROM visits WHERE id = v_link.visit_id;
                SELECT name INTO v_clinic FROM organizations WHERE id = v_link.org_id;
                SELECT name, phone INTO v_branch, v_phone FROM locations WHERE id = v_visit.location_id;
                -- A slot booked again for someone else keeps its visit row: a link made before the current booking is gone.
                IF v_link.expires_at <= now() OR v_visit.status NOT IN ('booked', 'confirmed') OR v_link.created_at < v_visit.created_at
                    OR v_visit.visit_date < (now() AT TIME ZONE 'Africa/Cairo')::date THEN
                    RETURN jsonb_build_object('state', 'gone', 'clinic_name', v_clinic, 'branch_name', v_branch, 'clinic_phone', v_phone);
                END IF;
                SELECT response INTO v_latest FROM visit_responses WHERE visit_id = v_visit.id AND created_at >= v_visit.created_at
                    ORDER BY created_at DESC, id DESC LIMIT 1;
                RETURN jsonb_build_object('state', 'ok', 'clinic_name', v_clinic, 'branch_name', v_branch, 'clinic_phone', v_phone,
                    'visit_date', v_visit.visit_date, 'scheduled_at', v_visit.scheduled_at, 'response', v_latest);
            END;
            $$;

            -- An answer from the page: a response for a link still good, and its null-device ledger row (the link's creator
            -- as the actor, so devices pull it). The same outcome as link_page for anything gone.
            CREATE FUNCTION link_respond(p_token_hash text, p_response text) RETURNS jsonb
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
            DECLARE v_page jsonb := link_page(p_token_hash); v_link record; v_id uuid := gen_random_uuid(); v_now timestamptz := now();
            BEGIN
                IF v_page->>'state' <> 'ok' THEN RETURN v_page; END IF;
                IF p_response IS NULL OR p_response NOT IN ('coming', 'postpone') THEN
                    RETURN v_page || jsonb_build_object('invalid', true);
                END IF;
                SELECT id, org_id, visit_id, created_by INTO v_link FROM visit_links WHERE token_hash = p_token_hash;
                -- The clinic's sync sequence lock, as every ledger writer takes it: a pull never passes a push still open.
                PERFORM pg_advisory_xact_lock(hashtextextended('sync_seq:' || v_link.org_id::text, 0));
                INSERT INTO visit_responses (id, org_id, visit_id, link_id, response, created_at)
                VALUES (v_id, v_link.org_id, v_link.visit_id, v_link.id, p_response, v_now);
                INSERT INTO sync_ledger (op_id, org_id, entity, entity_id, rev, actor_membership_id, device_id, applied_at, client_created_at)
                VALUES (gen_random_uuid(), v_link.org_id, 'visit_responses', v_id, 1, v_link.created_by, NULL, v_now, v_now);
                RETURN v_page || jsonb_build_object('response', p_response);
            END;
            $$;

            REVOKE EXECUTE ON FUNCTION link_page(text), link_respond(text, text) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION link_page(text), link_respond(text, text) TO clintra_app;
            RESET ROLE;
            REVOKE CREATE ON SCHEMA public FROM clintra_jobs;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP FUNCTION IF EXISTS link_respond(text, text);
            DROP FUNCTION IF EXISTS link_page(text);
            REVOKE INSERT (op_id, org_id, entity, entity_id, rev, actor_membership_id, device_id, applied_at, client_created_at)
                ON sync_ledger FROM clintra_jobs;
            REVOKE SELECT (id, name, phone) ON locations FROM clintra_jobs;
            REVOKE SELECT (id, name) ON organizations FROM clintra_jobs;
            REVOKE SELECT (id, org_id, location_id, status, visit_date, scheduled_at, created_at) ON visits FROM clintra_jobs;
            ALTER TABLE patients DROP COLUMN messages_opt_out;
            DROP TABLE visit_responses;
            DROP TABLE visit_links;
            SQL);
    }
};

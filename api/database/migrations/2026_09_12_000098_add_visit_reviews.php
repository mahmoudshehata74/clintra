<?php

use App\Support\Migrations\EnablesRowLevelSecurity;
use App\Support\Migrations\FunctionDefinitionPatch;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The visit-review assistant (AI.md; docs/design-phase-2-4.md, P10).
 *
 * - `clinic_review_settings`: per clinic, `mode` (off, silent, visible) and
 *   `monthly_cap`; read by the clinic's devices (SELECT under RLS), written
 *   only by platform.admin_set_review_settings, owned by
 *   clintra_admin_features, from the panel with step-up and the admin log.
 *   No row reads as off.
 * - `visit_reviews`: server-written, FORCE RLS, not synced, read over HTTP.
 *   clintra_app inserts a request and may cancel one; the worker claims and
 *   finishes them only through review_claim() and review_finish(), owned by
 *   clintra_jobs (BYPASSRLS), which clintra_worker may execute and nothing
 *   else. `input` is emptied when a review ends; its hash stays.
 * - `visit_review_marks`: append-only marks on a review (added, dismissed,
 *   useful, neutral, wrong).
 * - The patient's consent on patient_clinical_profiles: `review_consent`
 *   (yes, no, null), `review_consent_by`, `review_consent_at`, written like
 *   the rest of that row (synced, audited).
 */
return new class extends Migration
{
    use EnablesRowLevelSecurity;

    /** The consent columns devices write on patient_clinical_profiles (SyncedFixedColumnsTest reads this list). */
    public const PROFILE_WRITABLE = ['review_consent', 'review_consent_by', 'review_consent_at'];

    /** The columns clintra_app changes on a review: a cancel. */
    public const REVIEW_WRITABLE = ['status', 'finished_at', 'input'];

    public function up(): void
    {
        DB::statement('DROP FUNCTION IF EXISTS review_claim()');
        DB::statement('DROP FUNCTION IF EXISTS review_finish(uuid, jsonb)');
        DB::statement('DROP FUNCTION IF EXISTS platform.admin_set_review_settings(uuid, text, uuid, text, integer, boolean, uuid)');
        DB::statement('DROP FUNCTION IF EXISTS platform.admin_org_review_usage(uuid, uuid)');

        DB::unprepared(<<<'SQL'
            CREATE TABLE clinic_review_settings (
                org_id uuid PRIMARY KEY REFERENCES organizations (id) ON DELETE RESTRICT,
                mode text NOT NULL DEFAULT 'off',
                monthly_cap integer NOT NULL DEFAULT 500,
                updated_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT clinic_review_settings_mode_check CHECK (mode IN ('off', 'silent', 'visible')),
                CONSTRAINT clinic_review_settings_cap_check CHECK (monthly_cap BETWEEN 0 AND 100000)
            );

            CREATE TABLE visit_reviews (
                id uuid PRIMARY KEY,
                org_id uuid NOT NULL REFERENCES organizations (id) ON DELETE RESTRICT,
                location_id uuid NOT NULL,
                visit_id uuid NOT NULL,
                patient_id uuid NOT NULL,
                practitioner_id uuid NOT NULL,
                requested_by uuid NOT NULL,
                mode text NOT NULL,
                status text NOT NULL DEFAULT 'queued',
                input jsonb NULL,
                input_hash text NOT NULL,
                result jsonb NULL,
                failure text NULL,
                provider text NOT NULL,
                model text NULL,
                prompt_version text NOT NULL,
                input_tokens integer NOT NULL DEFAULT 0,
                output_tokens integer NOT NULL DEFAULT 0,
                created_at timestamptz NOT NULL DEFAULT now(),
                started_at timestamptz NULL,
                finished_at timestamptz NULL,
                CONSTRAINT visit_reviews_id_org_id_unique UNIQUE (id, org_id),
                CONSTRAINT visit_reviews_location_id_foreign FOREIGN KEY (location_id, org_id) REFERENCES locations (id, org_id) ON DELETE RESTRICT,
                CONSTRAINT visit_reviews_visit_id_foreign FOREIGN KEY (visit_id, org_id) REFERENCES visits (id, org_id) ON DELETE RESTRICT,
                CONSTRAINT visit_reviews_patient_id_foreign FOREIGN KEY (patient_id, org_id) REFERENCES patients (id, org_id) ON DELETE RESTRICT,
                CONSTRAINT visit_reviews_practitioner_id_foreign FOREIGN KEY (practitioner_id, org_id) REFERENCES practitioners (id, org_id) ON DELETE RESTRICT,
                CONSTRAINT visit_reviews_requested_by_foreign FOREIGN KEY (requested_by, org_id) REFERENCES memberships (id, org_id) ON DELETE RESTRICT,
                CONSTRAINT visit_reviews_mode_check CHECK (mode IN ('silent', 'visible')),
                CONSTRAINT visit_reviews_status_check CHECK (status IN ('queued', 'running', 'done', 'failed', 'cancelled', 'expired')),
                CONSTRAINT visit_reviews_input_hash_check CHECK (input_hash ~ '^[0-9a-f]{64}$'),
                -- An ended review keeps no input.
                CONSTRAINT visit_reviews_input_check CHECK (status IN ('queued', 'running') OR input IS NULL)
            );
            CREATE INDEX visit_reviews_org_id_index ON visit_reviews (org_id);
            CREATE INDEX visit_reviews_visit_id_index ON visit_reviews (visit_id);
            CREATE INDEX visit_reviews_location_id_index ON visit_reviews (location_id);
            CREATE INDEX visit_reviews_patient_id_index ON visit_reviews (patient_id);
            CREATE INDEX visit_reviews_practitioner_id_index ON visit_reviews (practitioner_id);
            CREATE INDEX visit_reviews_requested_by_index ON visit_reviews (requested_by);
            CREATE INDEX visit_reviews_queue_index ON visit_reviews (created_at) WHERE status IN ('queued', 'running');

            CREATE TABLE visit_review_marks (
                id uuid PRIMARY KEY,
                org_id uuid NOT NULL REFERENCES organizations (id) ON DELETE RESTRICT,
                review_id uuid NOT NULL,
                item smallint NULL,
                mark text NOT NULL,
                marked_by uuid NOT NULL,
                marked_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT visit_review_marks_review_id_foreign FOREIGN KEY (review_id, org_id) REFERENCES visit_reviews (id, org_id) ON DELETE RESTRICT,
                CONSTRAINT visit_review_marks_marked_by_foreign FOREIGN KEY (marked_by, org_id) REFERENCES memberships (id, org_id) ON DELETE RESTRICT,
                CONSTRAINT visit_review_marks_mark_check CHECK (mark IN ('added', 'dismissed', 'useful', 'neutral', 'wrong')),
                CONSTRAINT visit_review_marks_item_check CHECK (item IS NULL OR item BETWEEN 0 AND 20)
            );
            CREATE INDEX visit_review_marks_org_id_index ON visit_review_marks (org_id);
            CREATE INDEX visit_review_marks_review_id_index ON visit_review_marks (review_id);
            CREATE INDEX visit_review_marks_marked_by_index ON visit_review_marks (marked_by);

            ALTER TABLE patient_clinical_profiles
                ADD COLUMN review_consent text NULL,
                ADD COLUMN review_consent_by uuid NULL,
                ADD COLUMN review_consent_at timestamptz NULL,
                ADD CONSTRAINT patient_clinical_profiles_review_consent_check CHECK (review_consent IS NULL OR review_consent IN ('yes', 'no')),
                ADD CONSTRAINT patient_clinical_profiles_review_consent_shape CHECK (
                    (review_consent IS NULL) = (review_consent_by IS NULL) AND (review_consent IS NULL) = (review_consent_at IS NULL)
                ),
                ADD CONSTRAINT patient_clinical_profiles_review_consent_by_foreign FOREIGN KEY (review_consent_by, org_id)
                    REFERENCES memberships (id, org_id) ON DELETE RESTRICT;
            CREATE INDEX patient_clinical_profiles_review_consent_by_index ON patient_clinical_profiles (review_consent_by);
            SQL);

        foreach (['clinic_review_settings', 'visit_reviews', 'visit_review_marks'] as $table) {
            $this->enableRowLevelSecurity($table);
            DB::statement("CREATE POLICY {$table}_scope ON {$table} USING (org_id = current_org()) WITH CHECK (org_id = current_org())");
        }
        DB::statement('REVOKE INSERT, UPDATE, DELETE ON clinic_review_settings FROM clintra_app');
        DB::statement('REVOKE UPDATE, DELETE ON visit_reviews FROM clintra_app');
        DB::statement('GRANT UPDATE ('.implode(', ', self::REVIEW_WRITABLE).') ON visit_reviews TO clintra_app');
        DB::statement('REVOKE UPDATE, DELETE ON visit_review_marks FROM clintra_app');
        DB::statement('GRANT UPDATE ('.implode(', ', self::PROFILE_WRITABLE).') ON patient_clinical_profiles TO clintra_app');

        DB::unprepared(<<<'SQL'
            GRANT SELECT (id, full_name, phone) ON patients TO clintra_jobs;
            GRANT SELECT (id, patient_id, status, created_at, input, provider, prompt_version, input_tokens, output_tokens),
                UPDATE (status, input, result, failure, model, input_tokens, output_tokens, started_at, finished_at)
                ON visit_reviews TO clintra_jobs;
            GRANT CREATE ON SCHEMA public TO clintra_jobs;
            SET ROLE clintra_jobs;

            -- The worker's claim: expires what never finished within 2 minutes, then takes the oldest queued review.
            -- The patient's name and phone come along for the answer's check only (the scrubber); they never leave the worker.
            CREATE FUNCTION review_claim() RETURNS jsonb
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
            DECLARE v_id uuid; v_row record;
            BEGIN
                UPDATE visit_reviews SET status = 'expired', input = NULL, finished_at = now()
                    WHERE status IN ('queued', 'running') AND created_at < now() - interval '2 minutes';
                SELECT id INTO v_id FROM visit_reviews WHERE status = 'queued' ORDER BY created_at, id FOR UPDATE SKIP LOCKED LIMIT 1;
                IF v_id IS NULL THEN RETURN NULL; END IF;
                UPDATE visit_reviews SET status = 'running', started_at = now() WHERE id = v_id;
                SELECT r.id, r.input, r.provider, r.prompt_version, p.full_name, p.phone INTO v_row
                    FROM visit_reviews r JOIN patients p ON p.id = r.patient_id WHERE r.id = v_id;
                RETURN jsonb_build_object('id', v_row.id, 'input', v_row.input, 'provider', v_row.provider,
                    'prompt_version', v_row.prompt_version, 'name', v_row.full_name, 'phone', v_row.phone);
            END;
            $$;

            -- The worker's answer for a running review: done with its checked result, or failed with a named reason. A review
            -- cancelled or expired meanwhile is not written over, but the tokens the call spent are still counted.
            CREATE FUNCTION review_finish(p_id uuid, p jsonb) RETURNS jsonb
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
            BEGIN
                IF p IS NULL OR jsonb_typeof(p) <> 'object' OR p->>'status' NOT IN ('done', 'failed')
                    OR (p->>'status' = 'done' AND jsonb_typeof(p->'result') <> 'object')
                    OR (p->>'status' = 'failed' AND coalesce(p->>'failure', '') !~ '^[a-z_]{1,40}$') THEN
                    RETURN jsonb_build_object('ok', false, 'reason', 'invalid_payload');
                END IF;
                UPDATE visit_reviews SET
                    input_tokens = input_tokens + coalesce((p->>'input_tokens')::integer, 0),
                    output_tokens = output_tokens + coalesce((p->>'output_tokens')::integer, 0)
                WHERE id = p_id AND status IN ('cancelled', 'expired');
                IF FOUND THEN RETURN jsonb_build_object('ok', false); END IF;
                UPDATE visit_reviews SET
                    status = p->>'status',
                    result = CASE WHEN p->>'status' = 'done' THEN p->'result' END,
                    failure = CASE WHEN p->>'status' = 'failed' THEN p->>'failure' END,
                    model = nullif(p->>'model', ''),
                    input_tokens = input_tokens + coalesce((p->>'input_tokens')::integer, 0),
                    output_tokens = output_tokens + coalesce((p->>'output_tokens')::integer, 0),
                    input = NULL,
                    finished_at = now()
                WHERE id = p_id AND status = 'running';
                RETURN jsonb_build_object('ok', FOUND);
            END;
            $$;

            REVOKE EXECUTE ON FUNCTION review_claim(), review_finish(uuid, jsonb) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION review_claim(), review_finish(uuid, jsonb) TO clintra_worker;
            RESET ROLE;
            REVOKE CREATE ON SCHEMA public FROM clintra_jobs;
            SQL);

        $this->adminActions(true);
        DB::unprepared(<<<'SQL'
            GRANT SELECT (id) ON organizations TO clintra_admin_features;
            GRANT SELECT (org_id, mode), INSERT (org_id, mode, monthly_cap, updated_at), UPDATE (mode, monthly_cap, updated_at)
                ON clinic_review_settings TO clintra_admin_features;
            GRANT SELECT (id, ip, user_agent) ON platform.admin_sessions TO clintra_admin_features;
            GRANT USAGE ON SCHEMA platform TO clintra_admin_features;
            GRANT EXECUTE ON FUNCTION platform.admin_session_actor(uuid, text, boolean) TO clintra_admin_features;
            GRANT EXECUTE ON FUNCTION platform.admin_log_write(uuid, uuid, text, uuid, uuid, boolean, text, jsonb, inet, text) TO clintra_admin_features;
            GRANT CREATE ON SCHEMA platform TO clintra_admin_features;
            SET ROLE clintra_admin_features;

            -- The panel's switch: step-up, the confirmation to turn an off clinic on (a clinic already on changes its mode
            -- or cap without it), the admin log. Never content.
            CREATE FUNCTION platform.admin_set_review_settings(p_session uuid, p_otp text, p_org uuid, p_mode text,
                p_cap integer, p_confirmed boolean, p_log_id uuid) RETURNS jsonb
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, platform, pg_temp AS $$
            DECLARE
                v_state jsonb := platform.admin_session_actor(p_session, p_otp, true);
                v_admin uuid := (v_state->>'admin_user_id')::uuid;
                v_refusal text := v_state->>'reason';
                v_ip inet; v_agent text; v_org uuid; v_current text;
            BEGIN
                IF v_admin IS NOT NULL THEN
                    SELECT ip, user_agent INTO v_ip, v_agent FROM platform.admin_sessions WHERE id = p_session;
                END IF;
                SELECT id INTO v_org FROM organizations WHERE id = p_org;
                SELECT mode INTO v_current FROM clinic_review_settings WHERE org_id = p_org;
                IF v_refusal IS NULL THEN
                    IF v_org IS NULL THEN v_refusal := 'not_found';
                    ELSIF p_mode IS NULL OR p_mode NOT IN ('off', 'silent', 'visible') OR p_cap IS NULL OR p_cap NOT BETWEEN 0 AND 100000 THEN
                        v_refusal := 'invalid_payload';
                    ELSIF p_mode <> 'off' AND coalesce(v_current, 'off') = 'off' AND p_confirmed IS NOT TRUE THEN
                        v_refusal := 'confirmation_required';
                    ELSE
                        INSERT INTO clinic_review_settings (org_id, mode, monthly_cap, updated_at) VALUES (p_org, p_mode, p_cap, now())
                        ON CONFLICT (org_id) DO UPDATE SET mode = p_mode, monthly_cap = p_cap, updated_at = now();
                    END IF;
                END IF;
                PERFORM platform.admin_log_write(coalesce(p_log_id, gen_random_uuid()), v_admin, 'org.review_settings', v_org, p_org,
                    v_refusal IS NULL, v_refusal, v_state || jsonb_build_object('mode', p_mode, 'cap', p_cap), v_ip, v_agent);
                IF v_refusal IS NOT NULL THEN RETURN jsonb_build_object('ok', false, 'reason', v_refusal); END IF;
                RETURN jsonb_build_object('ok', true);
            END;
            $$;

            RESET ROLE;
            REVOKE CREATE ON SCHEMA platform FROM clintra_admin_features;
            REVOKE EXECUTE ON FUNCTION platform.admin_set_review_settings(uuid, text, uuid, text, integer, boolean, uuid) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION platform.admin_set_review_settings(uuid, text, uuid, text, integer, boolean, uuid) TO clintra_admin_app;

            -- The figures, owned by clintra_admin_stats like the clinic's other figures (000060, 000097).
            GRANT SELECT (org_id, mode, monthly_cap) ON clinic_review_settings TO clintra_admin_stats;
            GRANT SELECT (org_id, created_at, input_tokens, output_tokens) ON visit_reviews TO clintra_admin_stats;
            GRANT CREATE ON SCHEMA platform TO clintra_admin_stats;
            SET ROLE clintra_admin_stats;

            -- What the panel shows: the clinic's mode and cap, and this month's count and tokens; never content.
            CREATE FUNCTION platform.admin_org_review_usage(p_session uuid, p_org uuid) RETURNS jsonb
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, platform, pg_temp AS $$
            DECLARE v_state jsonb := platform.admin_session_actor(p_session, NULL, false); v_settings record;
                v_month timestamptz := date_trunc('month', now() AT TIME ZONE 'Africa/Cairo') AT TIME ZONE 'Africa/Cairo';
            BEGIN
                IF v_state->>'reason' IS NOT NULL OR p_org IS NULL THEN RETURN jsonb_build_object('ok', false); END IF;
                SELECT mode, monthly_cap INTO v_settings FROM clinic_review_settings WHERE org_id = p_org;
                RETURN jsonb_build_object('ok', true, 'mode', coalesce(v_settings.mode, 'off'), 'monthly_cap', coalesce(v_settings.monthly_cap, 500),
                    'month_count', (SELECT count(*) FROM visit_reviews WHERE org_id = p_org AND created_at >= v_month),
                    'month_tokens', (SELECT coalesce(sum(input_tokens + output_tokens), 0) FROM visit_reviews WHERE org_id = p_org AND created_at >= v_month));
            END;
            $$;

            RESET ROLE;
            REVOKE CREATE ON SCHEMA platform FROM clintra_admin_stats;
            REVOKE EXECUTE ON FUNCTION platform.admin_org_review_usage(uuid, uuid) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION platform.admin_org_review_usage(uuid, uuid) TO clintra_admin_app;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP FUNCTION IF EXISTS platform.admin_org_review_usage(uuid, uuid);
            DROP FUNCTION IF EXISTS platform.admin_set_review_settings(uuid, text, uuid, text, integer, boolean, uuid);
            REVOKE EXECUTE ON FUNCTION platform.admin_log_write(uuid, uuid, text, uuid, uuid, boolean, text, jsonb, inet, text) FROM clintra_admin_features;
            REVOKE EXECUTE ON FUNCTION platform.admin_session_actor(uuid, text, boolean) FROM clintra_admin_features;
            REVOKE USAGE ON SCHEMA platform FROM clintra_admin_features;
            REVOKE SELECT (id, ip, user_agent) ON platform.admin_sessions FROM clintra_admin_features;
            REVOKE SELECT (id) ON organizations FROM clintra_admin_features;
            DROP FUNCTION IF EXISTS review_finish(uuid, jsonb);
            DROP FUNCTION IF EXISTS review_claim();
            SQL);
        $this->adminActions(false);
        DB::unprepared(<<<'SQL'
            ALTER TABLE patient_clinical_profiles DROP CONSTRAINT patient_clinical_profiles_review_consent_by_foreign,
                DROP CONSTRAINT patient_clinical_profiles_review_consent_shape, DROP CONSTRAINT patient_clinical_profiles_review_consent_check,
                DROP COLUMN review_consent_at, DROP COLUMN review_consent_by, DROP COLUMN review_consent;
            DROP TABLE visit_review_marks;
            DROP TABLE visit_reviews;
            DROP TABLE clinic_review_settings;
            SQL);
    }

    /** platform.admin_log's action list before this migration (000087). */
    private const ACTIONS = "'admin.login','admin.logout','admin.password_change','figures.view','org.provision',".
        "'code.mint_request','code.mint_approve','device.revoke','org.disable','org.enable',".
        "'support.open','cli.provision','cli.mint','cli.revoke','cli.admin_create',".
        "'cli.org_disable','cli.org_enable','admin.log_view','practitioner.add','practitioner.deactivate','practitioner.activate',".
        "'admin.create','admin.create_approve','admin.enrol','cli.admin_totp_reset','cli.totp_key_rotate','cli.totp_seeds_encrypt'";

    private const NEW_ACTIONS = ",'org.review_settings'";

    private function adminActions(bool $withReview): void
    {
        // admin_log_write keeps its own list of the actions it accepts (000064, 000087): patched as its owner.
        $before = "'cli.totp_seeds_encrypt')";
        $after = "'cli.totp_seeds_encrypt','org.review_settings')";
        DB::statement('GRANT CREATE ON SCHEMA platform TO clintra_admin_auth');
        DB::statement('SET ROLE clintra_admin_auth');
        try {
            FunctionDefinitionPatch::run('platform.admin_log_write(uuid,uuid,text,uuid,uuid,boolean,text,jsonb,inet,text)',
                $withReview ? [$before => $after] : [$after => $before]);
        } finally {
            DB::statement('RESET ROLE');
            DB::statement('REVOKE CREATE ON SCHEMA platform FROM clintra_admin_auth');
        }
        DB::statement('ALTER TABLE platform.admin_log DROP CONSTRAINT admin_log_action_check');
        // admin_log is append-only: on the way down, rows with the new action stay, so the old check is not re-validated.
        DB::statement('ALTER TABLE platform.admin_log ADD CONSTRAINT admin_log_action_check CHECK (action IN ('
            .self::ACTIONS.($withReview ? self::NEW_ACTIONS.'))' : ')) NOT VALID'));
    }
};

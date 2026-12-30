<?php

use App\Support\Migrations\EnablesRowLevelSecurity;
use App\Support\Migrations\FunctionDefinitionPatch;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Automatic messages (SPEC, P9 B; screen 32), off everywhere by default.
 *
 * - `clinic_message_settings`: per clinic, on/off, which of the two kinds
 *   (confirmation, reminder), and the monthly cap. clintra_app only reads
 *   it; the panel writes it through admin_set_message_settings (owned by
 *   clintra_admin_features, step-up, admin log).
 * - `auto_messages` (pull-only, server-written): one row per visit, kind and
 *   visit time, so a moved visit is told again and nothing goes twice. No
 *   body and no phone. Every insert and change writes a null-device ledger
 *   row (the visit's creator as the actor), so devices pull it.
 * - `visit_responses.source_message_id`: a WhatsApp button reply's own
 *   message id, so a reply delivered twice is one answer.
 * - The worker (clintra_worker) executes messages_enqueue(), messages_claim()
 *   and messages_finish(), owned by clintra_jobs; the webhook (clintra_app,
 *   no clinic context) executes messages_webhook(). When: a confirmation two
 *   minutes after booking for a visit at least three hours away; a reminder
 *   from 18:00 Cairo the day before; nothing between 21:00 and 10:00. The
 *   visit, the clinic's switch, the patient's opt-out and phone, and the cap
 *   are read again at the claim; a claimed row gets its confirmation link
 *   (the worker's token, stored as its hash only).
 */
return new class extends Migration
{
    use EnablesRowLevelSecurity;

    public function up(): void
    {
        foreach (['messages_enqueue(timestamptz)', 'messages_claim(timestamptz, text)', 'messages_finish(uuid, jsonb)', 'messages_webhook(jsonb)',
            'auto_message_ledger(text, uuid)'] as $function) {
            DB::statement("DROP FUNCTION IF EXISTS {$function}");
        }
        DB::statement('DROP FUNCTION IF EXISTS platform.admin_set_message_settings(uuid, text, uuid, boolean, boolean, boolean, integer, uuid)');
        DB::statement('DROP FUNCTION IF EXISTS platform.admin_org_message_usage(uuid, uuid)');

        DB::unprepared(<<<'SQL'
            CREATE TABLE clinic_message_settings (
                org_id uuid PRIMARY KEY REFERENCES organizations (id) ON DELETE RESTRICT,
                enabled boolean NOT NULL DEFAULT false,
                confirmation boolean NOT NULL DEFAULT false,
                reminder boolean NOT NULL DEFAULT false,
                monthly_cap integer NOT NULL DEFAULT 300,
                updated_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT clinic_message_settings_cap_check CHECK (monthly_cap BETWEEN 0 AND 100000)
            );

            CREATE TABLE auto_messages (
                id uuid PRIMARY KEY,
                org_id uuid NOT NULL REFERENCES organizations (id) ON DELETE RESTRICT,
                location_id uuid NOT NULL,
                visit_id uuid NOT NULL,
                patient_id uuid NOT NULL,
                template_key text NOT NULL,
                visit_at timestamptz NOT NULL,
                -- The visit's booking (visits.created_at, renewed when a cancelled slot is booked again): one message per booking.
                booked_at timestamptz NOT NULL,
                status text NOT NULL DEFAULT 'queued',
                reason text NULL,
                provider_message_id text NULL,
                claimed_at timestamptz NULL,
                sent_at timestamptz NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                rev integer NOT NULL DEFAULT 1,
                CONSTRAINT auto_messages_visit_kind_time_unique UNIQUE (visit_id, template_key, visit_at, booked_at),
                CONSTRAINT auto_messages_provider_message_id_unique UNIQUE (provider_message_id),
                CONSTRAINT auto_messages_location_id_foreign FOREIGN KEY (location_id, org_id) REFERENCES locations (id, org_id) ON DELETE RESTRICT,
                CONSTRAINT auto_messages_visit_id_foreign FOREIGN KEY (visit_id, org_id) REFERENCES visits (id, org_id) ON DELETE RESTRICT,
                CONSTRAINT auto_messages_patient_id_foreign FOREIGN KEY (patient_id, org_id) REFERENCES patients (id, org_id) ON DELETE RESTRICT,
                CONSTRAINT auto_messages_template_key_check CHECK (template_key IN ('booking_confirmation', 'appointment_reminder')),
                CONSTRAINT auto_messages_status_check CHECK (status IN ('queued', 'sent', 'delivered', 'read', 'failed', 'skipped')),
                CONSTRAINT auto_messages_reason_check CHECK (reason IS NULL OR reason ~ '^[a-z_]{1,40}$')
            );
            CREATE INDEX auto_messages_org_id_index ON auto_messages (org_id);
            CREATE INDEX auto_messages_location_id_index ON auto_messages (location_id);
            CREATE INDEX auto_messages_patient_id_index ON auto_messages (patient_id);
            CREATE INDEX auto_messages_queue_index ON auto_messages (created_at) WHERE status = 'queued';
            CREATE TRIGGER auto_messages_enforce_rev BEFORE INSERT OR UPDATE ON auto_messages
                FOR EACH ROW EXECUTE FUNCTION enforce_row_rev();

            ALTER TABLE visit_responses ADD COLUMN source_message_id text NULL,
                ADD CONSTRAINT visit_responses_source_message_id_unique UNIQUE (source_message_id);
            SQL);

        foreach (['clinic_message_settings', 'auto_messages'] as $table) {
            $this->enableRowLevelSecurity($table);
            DB::statement("CREATE POLICY {$table}_scope ON {$table} USING (org_id = current_org()) WITH CHECK (org_id = current_org())");
            DB::statement("REVOKE INSERT, UPDATE, DELETE ON {$table} FROM clintra_app");
        }

        DB::unprepared(<<<'SQL'
            GRANT SELECT (org_id, enabled, confirmation, reminder, monthly_cap) ON clinic_message_settings TO clintra_jobs;
            GRANT SELECT (id, org_id, visit_id, patient_id, template_key, visit_at, booked_at, status, provider_message_id, claimed_at, sent_at,
                    created_at, rev),
                INSERT (id, org_id, location_id, visit_id, patient_id, template_key, visit_at, booked_at, status, created_at, updated_at),
                UPDATE (status, reason, provider_message_id, claimed_at, sent_at, updated_at)
                ON auto_messages TO clintra_jobs;
            GRANT SELECT (practitioner_id, created_by, patient_id) ON visits TO clintra_jobs;
            GRANT SELECT (id, full_name) ON practitioners TO clintra_jobs;
            GRANT SELECT (org_id, messages_opt_out, rev), UPDATE (messages_opt_out) ON patients TO clintra_jobs;
            GRANT SELECT (rev), INSERT (id, org_id, visit_id, token_hash, expires_at, created_by, created_at) ON visit_links TO clintra_jobs;
            GRANT SELECT (source_message_id), INSERT (source_message_id) ON visit_responses TO clintra_jobs;
            GRANT CREATE ON SCHEMA public TO clintra_jobs;
            SET ROLE clintra_jobs;

            -- A changed row's ledger entry, so devices pull it (the visit's creator as the actor; no device), under the
            -- clinic's sync sequence lock as every ledger writer takes it (a pull never passes a push still open).
            CREATE FUNCTION auto_message_ledger(p_entity text, p_id uuid) RETURNS void
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
            DECLARE v_org uuid; v_rev integer; v_actor uuid;
            BEGIN
                IF p_entity = 'auto_messages' THEN
                    SELECT m.org_id, m.rev, v.created_by INTO v_org, v_rev, v_actor FROM auto_messages m JOIN visits v ON v.id = m.visit_id WHERE m.id = p_id;
                ELSE
                    SELECT l.org_id, l.rev, l.created_by INTO v_org, v_rev, v_actor FROM visit_links l WHERE l.id = p_id;
                END IF;
                PERFORM pg_advisory_xact_lock(hashtextextended('sync_seq:' || v_org::text, 0));
                INSERT INTO sync_ledger (op_id, org_id, entity, entity_id, rev, actor_membership_id, device_id, applied_at, client_created_at)
                VALUES (gen_random_uuid(), v_org, p_entity, p_id, v_rev, v_actor, NULL, now(), now());
            END;
            $$;

            -- What is due now, queued once per visit, kind and visit time (a moved visit is due again).
            CREATE FUNCTION messages_enqueue(p_now timestamptz) RETURNS integer
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
            DECLARE v_row record; v_count integer := 0; v_id uuid; v_local timestamp := p_now AT TIME ZONE 'Africa/Cairo';
            BEGIN
                FOR v_row IN
                    SELECT v.id, v.org_id, v.location_id, v.patient_id, 'booking_confirmation' AS template_key,
                        coalesce(v.scheduled_at, (v.visit_date::timestamp AT TIME ZONE 'Africa/Cairo')) AS visit_at, v.created_at AS booked_at
                    FROM visits v JOIN clinic_message_settings s ON s.org_id = v.org_id AND s.enabled AND s.confirmation
                    WHERE v.status IN ('booked', 'confirmed') AND v.created_at <= p_now - interval '2 minutes'
                        AND v.created_at >= p_now - interval '1 day'
                        AND coalesce(v.scheduled_at, (v.visit_date::timestamp AT TIME ZONE 'Africa/Cairo')) >= p_now + interval '3 hours'
                    UNION ALL
                    SELECT v.id, v.org_id, v.location_id, v.patient_id, 'appointment_reminder',
                        coalesce(v.scheduled_at, (v.visit_date::timestamp AT TIME ZONE 'Africa/Cairo')), v.created_at
                    FROM visits v JOIN clinic_message_settings s ON s.org_id = v.org_id AND s.enabled AND s.reminder
                    WHERE v.status IN ('booked', 'confirmed') AND extract(hour FROM v_local) BETWEEN 18 AND 20
                        AND v.visit_date = (v_local::date + 1)
                LOOP
                    v_id := gen_random_uuid();
                    INSERT INTO auto_messages (id, org_id, location_id, visit_id, patient_id, template_key, visit_at, booked_at, status, created_at, updated_at)
                    VALUES (v_id, v_row.org_id, v_row.location_id, v_row.id, v_row.patient_id, v_row.template_key, v_row.visit_at, v_row.booked_at,
                        'queued', p_now, p_now)
                    ON CONFLICT (visit_id, template_key, visit_at, booked_at) DO NOTHING;
                    IF FOUND THEN
                        PERFORM auto_message_ledger('auto_messages', v_id);
                        v_count := v_count + 1;
                    END IF;
                END LOOP;
                RETURN v_count;
            END;
            $$;

            -- The oldest queued message that may go now, read again against its visit, the clinic, the patient and the
            -- cap (each refusal is the row's skipped reason); with its confirmation link stored from the worker's token
            -- hash. Nothing between 21:00 and 10:00 Cairo. Returns what the provider needs, or null.
            CREATE FUNCTION messages_claim(p_now timestamptz, p_token_hash text) RETURNS jsonb
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
            DECLARE
                v_local timestamp := p_now AT TIME ZONE 'Africa/Cairo';
                v_msg record; v_visit record; v_settings record; v_patient record; v_reason text; v_sent integer; v_link uuid;
            BEGIN
                IF extract(hour FROM v_local) < 10 OR extract(hour FROM v_local) >= 21 THEN RETURN NULL; END IF;
                IF p_token_hash IS NULL OR p_token_hash !~ '^[0-9a-f]{64}$' THEN RETURN NULL; END IF;
                LOOP
                    -- A claim the worker never finished (it died mid-send) may have gone out: never sent twice, it fails as unknown.
                    FOR v_msg IN SELECT id FROM auto_messages WHERE status = 'queued' AND claimed_at < p_now - interval '5 minutes'
                        FOR UPDATE SKIP LOCKED LOOP
                        UPDATE auto_messages SET status = 'failed', reason = 'unknown', updated_at = p_now WHERE id = v_msg.id;
                        PERFORM auto_message_ledger('auto_messages', v_msg.id);
                    END LOOP;
                    SELECT id, org_id, visit_id, patient_id, template_key, visit_at, booked_at INTO v_msg FROM auto_messages
                    WHERE status = 'queued' AND claimed_at IS NULL
                    ORDER BY created_at, id FOR UPDATE SKIP LOCKED LIMIT 1;
                    IF NOT FOUND THEN RETURN NULL; END IF;
                    SELECT id, status, visit_date, scheduled_at, location_id, practitioner_id, created_by, created_at INTO v_visit
                        FROM visits WHERE id = v_msg.visit_id;
                    SELECT enabled, confirmation, reminder, monthly_cap INTO v_settings FROM clinic_message_settings WHERE org_id = v_msg.org_id;
                    SELECT phone, messages_opt_out INTO v_patient FROM patients WHERE id = v_msg.patient_id;
                    SELECT count(*) INTO v_sent FROM auto_messages WHERE org_id = v_msg.org_id AND sent_at IS NOT NULL
                        AND sent_at >= (date_trunc('month', v_local) AT TIME ZONE 'Africa/Cairo');
                    v_reason := CASE
                        WHEN v_visit.status NOT IN ('booked', 'confirmed') OR v_visit.created_at <> v_msg.booked_at
                            OR coalesce(v_visit.scheduled_at, (v_visit.visit_date::timestamp AT TIME ZONE 'Africa/Cairo')) <> v_msg.visit_at
                            THEN 'visit_changed'
                        WHEN v_settings.enabled IS NOT TRUE
                            OR (v_msg.template_key = 'booking_confirmation' AND v_settings.confirmation IS NOT TRUE)
                            OR (v_msg.template_key = 'appointment_reminder' AND v_settings.reminder IS NOT TRUE) THEN 'turned_off'
                        WHEN v_patient.messages_opt_out THEN 'opted_out'
                        WHEN v_patient.phone IS NULL OR v_patient.phone !~ '^\+20[0-9]{10}$' THEN 'no_phone'
                        WHEN v_sent >= v_settings.monthly_cap THEN 'cap_reached'
                        WHEN v_msg.template_key = 'booking_confirmation' AND v_msg.visit_at < p_now + interval '3 hours' THEN 'too_late'
                        WHEN v_msg.template_key = 'appointment_reminder' AND v_local::date >= v_visit.visit_date THEN 'too_late'
                        WHEN v_msg.visit_at <= p_now THEN 'too_late'
                        END;
                    IF v_reason IS NOT NULL THEN
                        UPDATE auto_messages SET status = 'skipped', reason = v_reason, updated_at = p_now WHERE id = v_msg.id;
                        PERFORM auto_message_ledger('auto_messages', v_msg.id);
                        CONTINUE;
                    END IF;
                    UPDATE auto_messages SET claimed_at = p_now, updated_at = p_now WHERE id = v_msg.id;
                    v_link := gen_random_uuid();
                    INSERT INTO visit_links (id, org_id, visit_id, token_hash, expires_at, created_by, created_at)
                    VALUES (v_link, v_msg.org_id, v_visit.id, p_token_hash,
                        ((v_visit.visit_date + 1)::timestamp AT TIME ZONE 'Africa/Cairo') - interval '1 millisecond', v_visit.created_by, p_now);
                    -- Devices pull the link too (the weekly report counts it).
                    PERFORM auto_message_ledger('visit_links', v_link);
                    RETURN jsonb_build_object('id', v_msg.id, 'template_key', v_msg.template_key, 'phone', v_patient.phone,
                        'clinic_name', (SELECT name FROM organizations WHERE id = v_msg.org_id),
                        'doctor_name', (SELECT full_name FROM practitioners WHERE id = v_visit.practitioner_id),
                        'clinic_phone', (SELECT phone FROM locations WHERE id = v_visit.location_id),
                        'visit_date', v_visit.visit_date, 'scheduled_at', v_visit.scheduled_at);
                END LOOP;
            END;
            $$;

            -- The provider's answer for a claimed message: sent with its message id, or failed with a named reason.
            CREATE FUNCTION messages_finish(p_id uuid, p jsonb) RETURNS jsonb
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
            BEGIN
                IF p IS NULL OR p->>'status' NOT IN ('sent', 'failed')
                    OR (p->>'status' = 'sent' AND coalesce(p->>'provider_message_id', '') !~ '^[A-Za-z0-9._:=+-]{1,200}$')
                    OR (p->>'status' = 'failed' AND coalesce(p->>'reason', '') !~ '^[a-z_]{1,40}$') THEN
                    RETURN jsonb_build_object('ok', false, 'reason', 'invalid_payload');
                END IF;
                UPDATE auto_messages SET status = p->>'status', reason = CASE WHEN p->>'status' = 'failed' THEN p->>'reason' END,
                    provider_message_id = CASE WHEN p->>'status' = 'sent' THEN p->>'provider_message_id' END,
                    sent_at = CASE WHEN p->>'status' = 'sent' THEN now() END, updated_at = now()
                WHERE id = p_id AND status = 'queued' AND claimed_at IS NOT NULL;
                IF NOT FOUND THEN RETURN jsonb_build_object('ok', false); END IF;
                PERFORM auto_message_ledger('auto_messages', p_id);
                RETURN jsonb_build_object('ok', true);
            END;
            $$;

            -- A verified webhook's payload (WhatsApp Cloud API): delivery statuses move a sent message forward (never back);
            -- a button reply "هاجي" / "عايز أأجّل" to a sent message is that visit's answer, once per reply id; a "وقف"
            -- text stops automatic messages for every patient with that phone. Returns what it applied.
            CREATE FUNCTION messages_webhook(p jsonb) RETURNS jsonb
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
            DECLARE
                v_change jsonb; v_status jsonb; v_message jsonb; v_msg record; v_applied integer := 0; v_text text;
                v_response text; v_id uuid; v_patient record;
                v_rank jsonb := '{"sent": 1, "delivered": 2, "read": 3}';
            BEGIN
                FOR v_change IN SELECT c FROM jsonb_array_elements(coalesce(p->'entry', '[]')) e, jsonb_array_elements(coalesce(e->'changes', '[]')) c LOOP
                    FOR v_status IN SELECT s FROM jsonb_array_elements(coalesce(v_change->'value'->'statuses', '[]')) s LOOP
                        SELECT id, status INTO v_msg FROM auto_messages WHERE provider_message_id = v_status->>'id';
                        CONTINUE WHEN NOT FOUND;
                        IF v_status->>'status' = 'failed' AND v_msg.status IN ('sent', 'delivered', 'read') THEN
                            UPDATE auto_messages SET status = 'failed', reason = 'provider_failed', updated_at = now() WHERE id = v_msg.id;
                        ELSIF v_rank ? (v_status->>'status') AND v_rank ? v_msg.status
                            AND (v_rank->>(v_status->>'status'))::int > (v_rank->>v_msg.status)::int THEN
                            UPDATE auto_messages SET status = v_status->>'status', updated_at = now() WHERE id = v_msg.id;
                        ELSE
                            CONTINUE;
                        END IF;
                        PERFORM auto_message_ledger('auto_messages', v_msg.id);
                        v_applied := v_applied + 1;
                    END LOOP;
                    FOR v_message IN SELECT m FROM jsonb_array_elements(coalesce(v_change->'value'->'messages', '[]')) m LOOP
                        v_text := btrim(coalesce(v_message->'button'->>'text', v_message->'button'->>'payload', v_message->'text'->>'body', ''));
                        IF v_text IN ('وقف', 'STOP', 'stop') AND coalesce(v_message->>'from', '') ~ '^20[0-9]{10}$' THEN
                            FOR v_patient IN SELECT id, org_id FROM patients WHERE phone = '+' || (v_message->>'from') AND NOT messages_opt_out LOOP
                                PERFORM pg_advisory_xact_lock(hashtextextended('sync_seq:' || v_patient.org_id::text, 0));
                                UPDATE patients SET messages_opt_out = true WHERE id = v_patient.id;
                                INSERT INTO sync_ledger (op_id, org_id, entity, entity_id, rev, actor_membership_id, device_id, applied_at, client_created_at)
                                SELECT gen_random_uuid(), v_patient.org_id, 'patients', v_patient.id, (SELECT rev FROM patients WHERE id = v_patient.id),
                                    (SELECT created_by FROM visits WHERE patient_id = v_patient.id ORDER BY created_at DESC LIMIT 1), NULL, now(), now()
                                WHERE EXISTS (SELECT 1 FROM visits WHERE patient_id = v_patient.id);
                                v_applied := v_applied + 1;
                            END LOOP;
                            CONTINUE;
                        END IF;
                        v_response := CASE v_text WHEN 'هاجي' THEN 'coming' WHEN 'عايز أأجّل' THEN 'postpone' END;
                        CONTINUE WHEN v_response IS NULL OR coalesce(v_message->>'id', '') = '';
                        SELECT m.id, m.org_id, m.visit_id, v.created_by INTO v_msg FROM auto_messages m JOIN visits v ON v.id = m.visit_id
                            WHERE m.provider_message_id = v_message->'context'->>'id' AND v.status IN ('booked', 'confirmed');
                        CONTINUE WHEN NOT FOUND;
                        v_id := gen_random_uuid();
                        PERFORM pg_advisory_xact_lock(hashtextextended('sync_seq:' || v_msg.org_id::text, 0));
                        INSERT INTO visit_responses (id, org_id, visit_id, link_id, response, created_at, source_message_id)
                        VALUES (v_id, v_msg.org_id, v_msg.visit_id, NULL, v_response, now(), v_message->>'id')
                        ON CONFLICT (source_message_id) DO NOTHING;
                        CONTINUE WHEN NOT FOUND;
                        INSERT INTO sync_ledger (op_id, org_id, entity, entity_id, rev, actor_membership_id, device_id, applied_at, client_created_at)
                        VALUES (gen_random_uuid(), v_msg.org_id, 'visit_responses', v_id, 1, v_msg.created_by, NULL, now(), now());
                        v_applied := v_applied + 1;
                    END LOOP;
                END LOOP;
                RETURN jsonb_build_object('applied', v_applied);
            END;
            $$;

            REVOKE EXECUTE ON FUNCTION auto_message_ledger(text, uuid), messages_enqueue(timestamptz), messages_claim(timestamptz, text),
                messages_finish(uuid, jsonb), messages_webhook(jsonb) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION messages_enqueue(timestamptz), messages_claim(timestamptz, text), messages_finish(uuid, jsonb) TO clintra_worker;
            GRANT EXECUTE ON FUNCTION messages_webhook(jsonb) TO clintra_app;
            RESET ROLE;
            REVOKE CREATE ON SCHEMA public FROM clintra_jobs;
            SQL);

        $this->adminActions(true);
        DB::unprepared(<<<'SQL'
            GRANT SELECT (org_id), INSERT (org_id, enabled, confirmation, reminder, monthly_cap, updated_at),
                UPDATE (enabled, confirmation, reminder, monthly_cap, updated_at) ON clinic_message_settings TO clintra_admin_features;
            GRANT CREATE ON SCHEMA platform TO clintra_admin_features;
            SET ROLE clintra_admin_features;

            -- The panel's switch for automatic messages: step-up and the admin log. Never content.
            CREATE FUNCTION platform.admin_set_message_settings(p_session uuid, p_otp text, p_org uuid, p_enabled boolean,
                p_confirmation boolean, p_reminder boolean, p_cap integer, p_log_id uuid) RETURNS jsonb
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, platform, pg_temp AS $$
            DECLARE
                v_state jsonb := platform.admin_session_actor(p_session, p_otp, true);
                v_admin uuid := (v_state->>'admin_user_id')::uuid;
                v_refusal text := v_state->>'reason';
                v_ip inet; v_agent text; v_org uuid;
            BEGIN
                IF v_admin IS NOT NULL THEN
                    SELECT ip, user_agent INTO v_ip, v_agent FROM platform.admin_sessions WHERE id = p_session;
                END IF;
                SELECT id INTO v_org FROM organizations WHERE id = p_org;
                IF v_refusal IS NULL THEN
                    IF v_org IS NULL THEN v_refusal := 'not_found';
                    ELSIF p_enabled IS NULL OR p_confirmation IS NULL OR p_reminder IS NULL OR p_cap IS NULL OR p_cap NOT BETWEEN 0 AND 100000 THEN
                        v_refusal := 'invalid_payload';
                    ELSE
                        INSERT INTO clinic_message_settings (org_id, enabled, confirmation, reminder, monthly_cap, updated_at)
                        VALUES (p_org, p_enabled, p_confirmation, p_reminder, p_cap, now())
                        ON CONFLICT (org_id) DO UPDATE SET enabled = p_enabled, confirmation = p_confirmation,
                            reminder = p_reminder, monthly_cap = p_cap, updated_at = now();
                    END IF;
                END IF;
                PERFORM platform.admin_log_write(coalesce(p_log_id, gen_random_uuid()), v_admin, 'org.message_settings', v_org, p_org,
                    v_refusal IS NULL, v_refusal, v_state || jsonb_build_object('enabled', p_enabled, 'confirmation', p_confirmation,
                        'reminder', p_reminder, 'cap', p_cap), v_ip, v_agent);
                IF v_refusal IS NOT NULL THEN RETURN jsonb_build_object('ok', false, 'reason', v_refusal); END IF;
                RETURN jsonb_build_object('ok', true);
            END;
            $$;

            RESET ROLE;
            REVOKE CREATE ON SCHEMA platform FROM clintra_admin_features;
            REVOKE EXECUTE ON FUNCTION platform.admin_set_message_settings(uuid, text, uuid, boolean, boolean, boolean, integer, uuid) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION platform.admin_set_message_settings(uuid, text, uuid, boolean, boolean, boolean, integer, uuid) TO clintra_admin_app;

            GRANT SELECT (org_id, enabled, confirmation, reminder, monthly_cap) ON clinic_message_settings TO clintra_admin_stats;
            GRANT SELECT (org_id, sent_at) ON auto_messages TO clintra_admin_stats;
            GRANT CREATE ON SCHEMA platform TO clintra_admin_stats;
            SET ROLE clintra_admin_stats;

            -- What the panel shows: the clinic's switches and cap, and this month's messages sent; never content.
            CREATE FUNCTION platform.admin_org_message_usage(p_session uuid, p_org uuid) RETURNS jsonb
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, platform, pg_temp AS $$
            DECLARE v_state jsonb := platform.admin_session_actor(p_session, NULL, false); v_settings record;
                v_month timestamptz := date_trunc('month', now() AT TIME ZONE 'Africa/Cairo') AT TIME ZONE 'Africa/Cairo';
            BEGIN
                IF v_state->>'reason' IS NOT NULL OR p_org IS NULL THEN RETURN jsonb_build_object('ok', false); END IF;
                SELECT enabled, confirmation, reminder, monthly_cap INTO v_settings FROM clinic_message_settings WHERE org_id = p_org;
                RETURN jsonb_build_object('ok', true, 'enabled', coalesce(v_settings.enabled, false),
                    'confirmation', coalesce(v_settings.confirmation, false), 'reminder', coalesce(v_settings.reminder, false),
                    'monthly_cap', coalesce(v_settings.monthly_cap, 300),
                    'month_sent', (SELECT count(*) FROM auto_messages WHERE org_id = p_org AND sent_at >= v_month));
            END;
            $$;

            RESET ROLE;
            REVOKE CREATE ON SCHEMA platform FROM clintra_admin_stats;
            REVOKE EXECUTE ON FUNCTION platform.admin_org_message_usage(uuid, uuid) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION platform.admin_org_message_usage(uuid, uuid) TO clintra_admin_app;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP FUNCTION IF EXISTS platform.admin_org_message_usage(uuid, uuid);
            DROP FUNCTION IF EXISTS platform.admin_set_message_settings(uuid, text, uuid, boolean, boolean, boolean, integer, uuid);
            DROP FUNCTION IF EXISTS messages_webhook(jsonb);
            DROP FUNCTION IF EXISTS messages_finish(uuid, jsonb);
            DROP FUNCTION IF EXISTS messages_claim(timestamptz, text);
            DROP FUNCTION IF EXISTS messages_enqueue(timestamptz);
            DROP FUNCTION IF EXISTS auto_message_ledger(text, uuid);
            REVOKE SELECT (source_message_id) ON visit_responses FROM clintra_jobs;
            REVOKE SELECT (rev), INSERT (id, org_id, visit_id, token_hash, expires_at, created_by, created_at) ON visit_links FROM clintra_jobs;
            REVOKE SELECT (org_id, messages_opt_out, rev), UPDATE (messages_opt_out) ON patients FROM clintra_jobs;
            REVOKE SELECT (id, full_name) ON practitioners FROM clintra_jobs;
            REVOKE SELECT (practitioner_id, created_by, patient_id) ON visits FROM clintra_jobs;
            ALTER TABLE visit_responses DROP CONSTRAINT visit_responses_source_message_id_unique, DROP COLUMN source_message_id;
            DROP TABLE auto_messages;
            DROP TABLE clinic_message_settings;
            SQL);
        $this->adminActions(false);
    }

    /** platform.admin_log's action list before this migration (000087, 000098). */
    private const ACTIONS = "'admin.login','admin.logout','admin.password_change','figures.view','org.provision',".
        "'code.mint_request','code.mint_approve','device.revoke','org.disable','org.enable',".
        "'support.open','cli.provision','cli.mint','cli.revoke','cli.admin_create',".
        "'cli.org_disable','cli.org_enable','admin.log_view','practitioner.add','practitioner.deactivate','practitioner.activate',".
        "'admin.create','admin.create_approve','admin.enrol','cli.admin_totp_reset','cli.totp_key_rotate','cli.totp_seeds_encrypt',".
        "'org.review_settings'";

    private const NEW_ACTIONS = ",'org.message_settings'";

    private function adminActions(bool $withMessages): void
    {
        // admin_log_write keeps its own list of the actions it accepts (000064, 000087): patched as its owner.
        $before = "'org.review_settings')";
        $after = "'org.review_settings','org.message_settings')";
        DB::statement('GRANT CREATE ON SCHEMA platform TO clintra_admin_auth');
        DB::statement('SET ROLE clintra_admin_auth');
        try {
            FunctionDefinitionPatch::run('platform.admin_log_write(uuid,uuid,text,uuid,uuid,boolean,text,jsonb,inet,text)',
                $withMessages ? [$before => $after] : [$after => $before]);
        } finally {
            DB::statement('RESET ROLE');
            DB::statement('REVOKE CREATE ON SCHEMA platform FROM clintra_admin_auth');
        }
        DB::statement('ALTER TABLE platform.admin_log DROP CONSTRAINT admin_log_action_check');
        // admin_log is append-only: on the way down, rows with the new action stay, so the old check is not re-validated.
        DB::statement('ALTER TABLE platform.admin_log ADD CONSTRAINT admin_log_action_check CHECK (action IN ('
            .self::ACTIONS.($withMessages ? self::NEW_ACTIONS.'))' : ')) NOT VALID'));
    }
};

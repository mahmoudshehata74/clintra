<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The live turn, automatic (TURN.md, part 4): three more kinds of automatic
 * message through P9's worker, off for every clinic until the panel turns
 * them on (`clinic_message_settings.turn`, one switch beside confirmation and
 * reminder, the same monthly cap).
 *
 * - `turn_link`: a same-day booking the confirmation skips (less than 3 hours
 *   away, every queue booking of the day), 2 minutes after it is made.
 * - `turn_near` and `doctor_late`: queued by the worker through
 *   turn_enqueue() after it reads turn_candidates() and computes each turn in
 *   PHP (App\Support\Turn\TurnCalculator); `turn_near` goes first in the queue.
 * - Once per visit per kind (the table's unique key). Read again right before
 *   sending (messages_claim): still not arrived, the branch's data under 3
 *   minutes old, not opted out, not messaged by the front desk for the same
 *   thing in the last 30 minutes; "still near" is the worker's own check, a
 *   message no longer near is finished as skipped. They follow the session,
 *   not 10:00 to 21:00: from 2 hours before the doctor's start, never between
 *   01:00 and 08:00 Cairo.
 * - The panel's switch is a ninth argument of platform.admin_set_message_settings
 *   (step-up, the admin log; left as it is when null), its state in
 *   platform.admin_org_message_usage.
 */
return new class extends Migration
{
    private const TURN_KINDS = "'turn_link', 'turn_near', 'doctor_late'";

    public function up(): void
    {
        // Functions outlive migrate:fresh's dropped tables (as 000099 notes): start from none.
        DB::unprepared(<<<'SQL'
            DROP FUNCTION IF EXISTS messages_link(uuid, text);
            DROP FUNCTION IF EXISTS turn_enqueue(timestamptz, uuid, text);
            DROP FUNCTION IF EXISTS turn_candidates(timestamptz);
            DROP FUNCTION IF EXISTS turn_day_facts(uuid, uuid, date);
            SQL);
        DB::unprepared(<<<'SQL'
            ALTER TABLE clinic_message_settings ADD COLUMN turn boolean NOT NULL DEFAULT false;
            ALTER TABLE auto_messages DROP CONSTRAINT auto_messages_template_key_check;
            ALTER TABLE auto_messages ADD CONSTRAINT auto_messages_template_key_check
                CHECK (template_key IN ('booking_confirmation', 'appointment_reminder', 'turn_link', 'turn_near', 'doctor_late'));
            CREATE INDEX messages_visit_id_template_key_index ON messages (visit_id, template_key);

            GRANT SELECT (turn) ON clinic_message_settings TO clintra_jobs;
            GRANT SELECT (location_id, enabled, near_at) ON turn_settings TO clintra_jobs;
            GRANT SELECT (org_id, synced_at) ON device_syncs TO clintra_jobs;
            GRANT SELECT (position, arrived_at, started_at, ended_at) ON visits TO clintra_jobs;
            GRANT SELECT (practitioner_id, location_id, date, delay_minutes) ON day_state TO clintra_jobs;
            GRANT SELECT (practitioner_id, location_id, weekday, start_time) ON schedules TO clintra_jobs;
            GRANT SELECT (practitioner_id, date, type, start_time) ON schedule_exceptions TO clintra_jobs;
            GRANT SELECT (visit_id, template_key, attempted_at) ON messages TO clintra_jobs;
            -- turn_enqueue() queues again a message skipped only because the queue had not moved.
            GRANT SELECT (reason) ON auto_messages TO clintra_jobs;
            -- SELECT too: a null p_turn keeps the stored value (ON CONFLICT ... coalesce(p_turn, clinic_message_settings.turn)).
            GRANT SELECT (turn), UPDATE (turn), INSERT (turn) ON clinic_message_settings TO clintra_admin_features;
            GRANT SELECT (turn) ON clinic_message_settings TO clintra_admin_stats;
            GRANT CREATE ON SCHEMA public TO clintra_jobs;
            SET ROLE clintra_jobs;

            -- The turn's facts for one doctor's day at one branch, as link_page() gives them, with each visit's id and its
            -- patient's flags for the worker (never a name). p_day is the visit day.
            CREATE FUNCTION turn_day_facts(p_practitioner uuid, p_location uuid, p_day date) RETURNS jsonb
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
            DECLARE v_rows jsonb; v_start time; v_exception record; v_delay integer; v_median numeric; v_count integer; v_synced timestamptz;
                v_near integer;
            BEGIN
                SELECT jsonb_agg(jsonb_build_object('id', v.id, 'status', v.status, 'position', v.position, 'scheduled_at', v.scheduled_at, 'arrived_at', v.arrived_at,
                        'started_at', v.started_at, 'ended_at', v.ended_at) ORDER BY v.id) INTO v_rows
                    FROM visits v WHERE v.practitioner_id = p_practitioner AND v.location_id = p_location AND v.visit_date = p_day;
                SELECT type, start_time INTO v_exception FROM schedule_exceptions WHERE practitioner_id = p_practitioner AND date = p_day LIMIT 1;
                SELECT start_time INTO v_start FROM schedules WHERE practitioner_id = p_practitioner AND location_id = p_location
                    AND weekday = extract(dow FROM p_day)::integer;
                IF v_exception.type = 'closed' THEN v_start := NULL;
                ELSIF v_exception.type = 'shifted' AND v_exception.start_time IS NOT NULL THEN v_start := v_exception.start_time;
                END IF;
                SELECT delay_minutes INTO v_delay FROM day_state WHERE practitioner_id = p_practitioner AND location_id = p_location AND date = p_day;
                SELECT percentile_cont(0.5) WITHIN GROUP (ORDER BY extract(epoch FROM ended_at - started_at) / 60), count(*) INTO v_median, v_count
                    FROM visits WHERE practitioner_id = p_practitioner AND location_id = p_location AND status = 'completed'
                        AND visit_date >= p_day - 30 AND visit_date < p_day AND started_at IS NOT NULL AND ended_at IS NOT NULL;
                SELECT max(d.synced_at) INTO v_synced FROM device_syncs d WHERE d.org_id = (SELECT org_id FROM visits
                    WHERE practitioner_id = p_practitioner AND location_id = p_location AND visit_date = p_day LIMIT 1);
                SELECT near_at INTO v_near FROM turn_settings WHERE location_id = p_location;
                RETURN jsonb_build_object('near_at', coalesce(v_near, 4), 'delay_minutes', coalesce(v_delay, 0),
                    'session_start', CASE WHEN v_start IS NULL THEN NULL ELSE (p_day + v_start) AT TIME ZONE 'Africa/Cairo' END,
                    'history_median', v_median, 'history_count', v_count, 'synced_at', v_synced, 'visits', coalesce(v_rows, '[]'));
            END;
            $$;

            -- Every doctor's day, today (and yesterday's until 06:00), at a branch of a clinic with the turn's messages on,
            -- that still has someone booked: what the worker computes near and late from.
            CREATE FUNCTION turn_candidates(p_now timestamptz) RETURNS jsonb
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
            DECLARE v_local timestamp := p_now AT TIME ZONE 'Africa/Cairo'; v_out jsonb := '[]'; v_group record;
            BEGIN
                FOR v_group IN
                    SELECT DISTINCT v.practitioner_id, v.location_id, v.visit_date FROM visits v
                    JOIN clinic_message_settings s ON s.org_id = v.org_id AND s.enabled AND s.turn
                    LEFT JOIN turn_settings t ON t.location_id = v.location_id
                    WHERE coalesce(t.enabled, true) AND v.status IN ('booked', 'confirmed')
                        AND (v.visit_date = v_local::date OR (extract(hour FROM v_local) < 6 AND v.visit_date = v_local::date - 1))
                LOOP
                    v_out := v_out || jsonb_build_array(turn_day_facts(v_group.practitioner_id, v_group.location_id, v_group.visit_date));
                END LOOP;
                RETURN v_out;
            END;
            $$;

            -- The link of a claimed turn message the worker is sending (messages_claim makes none for the turn's kinds).
            CREATE FUNCTION messages_link(p_id uuid, p_token_hash text) RETURNS boolean
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
            DECLARE v_msg record; v_visit record; v_link uuid := gen_random_uuid();
            BEGIN
                IF p_token_hash IS NULL OR p_token_hash !~ '^[0-9a-f]{64}$' THEN RETURN false; END IF;
                SELECT id, org_id, visit_id, claimed_at INTO v_msg FROM auto_messages
                    WHERE id = p_id AND status = 'queued' AND claimed_at IS NOT NULL AND template_key IN ('turn_link', 'turn_near', 'doctor_late');
                IF NOT FOUND THEN RETURN false; END IF;
                SELECT id, visit_date, created_by INTO v_visit FROM visits WHERE id = v_msg.visit_id;
                INSERT INTO visit_links (id, org_id, visit_id, token_hash, expires_at, created_by, created_at)
                VALUES (v_link, v_msg.org_id, v_visit.id, p_token_hash,
                    ((v_visit.visit_date + 1)::timestamp + interval '6 hours') AT TIME ZONE 'Africa/Cairo', v_visit.created_by, v_msg.claimed_at);
                PERFORM auto_message_ledger('visit_links', v_link);
                RETURN true;
            END;
            $$;

            -- A near or late message for one visit, once: only for a visit still booked, at a branch with the turn on, in a
            -- clinic with the turn's messages on. Whether it is near or late is the worker's computation. One skipped
            -- because the queue had not moved was never sent: it is queued again once the worker finds it near again.
            CREATE FUNCTION turn_enqueue(p_now timestamptz, p_visit uuid, p_kind text) RETURNS boolean
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
            DECLARE v_visit record; v_id uuid := gen_random_uuid();
            BEGIN
                IF p_kind NOT IN ('turn_near', 'doctor_late') THEN RETURN false; END IF;
                SELECT v.id, v.org_id, v.location_id, v.patient_id, v.visit_date, v.scheduled_at, v.created_at INTO v_visit FROM visits v
                    JOIN clinic_message_settings s ON s.org_id = v.org_id AND s.enabled AND s.turn
                    LEFT JOIN turn_settings t ON t.location_id = v.location_id
                    WHERE v.id = p_visit AND v.status IN ('booked', 'confirmed') AND coalesce(t.enabled, true);
                IF NOT FOUND THEN RETURN false; END IF;
                INSERT INTO auto_messages (id, org_id, location_id, visit_id, patient_id, template_key, visit_at, booked_at, status, created_at, updated_at)
                VALUES (v_id, v_visit.org_id, v_visit.location_id, v_visit.id, v_visit.patient_id, p_kind,
                    coalesce(v_visit.scheduled_at, (v_visit.visit_date::timestamp AT TIME ZONE 'Africa/Cairo')), v_visit.created_at, 'queued', p_now, p_now)
                ON CONFLICT (visit_id, template_key, visit_at, booked_at) DO UPDATE
                    SET status = 'queued', reason = NULL, claimed_at = NULL, updated_at = p_now
                    WHERE auto_messages.status = 'skipped' AND auto_messages.reason = 'no_movement'
                RETURNING id INTO v_id;
                IF NOT FOUND THEN RETURN false; END IF;
                PERFORM auto_message_ledger('auto_messages', v_id);
                RETURN true;
            END;
            $$;
            SQL);
        DB::unprepared($this->enqueue(withTurn: true));
        DB::unprepared($this->claim());
        DB::unprepared($this->finish(withSkip: true));
        DB::unprepared(<<<'SQL'
            REVOKE EXECUTE ON FUNCTION turn_day_facts(uuid, uuid, date), turn_candidates(timestamptz), turn_enqueue(timestamptz, uuid, text),
                messages_link(uuid, text) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION turn_candidates(timestamptz), turn_enqueue(timestamptz, uuid, text), messages_link(uuid, text) TO clintra_worker;
            RESET ROLE;
            REVOKE CREATE ON SCHEMA public FROM clintra_jobs;

            SQL);
        DB::unprepared($this->settings(withTurn: true));
        DB::unprepared($this->usage(withTurn: true));
    }

    public function down(): void
    {
        DB::unprepared($this->usage(withTurn: false));
        DB::unprepared($this->settings(withTurn: false));
        DB::unprepared(<<<'SQL'
            GRANT CREATE ON SCHEMA public TO clintra_jobs;
            SET ROLE clintra_jobs;
            SQL);
        DB::unprepared($this->finish(withSkip: false));
        DB::unprepared($this->previous('messages_claim'));
        DB::unprepared($this->enqueue(withTurn: false));
        DB::unprepared(<<<'SQL'
            DROP FUNCTION IF EXISTS messages_link(uuid, text);
            DROP FUNCTION IF EXISTS turn_enqueue(timestamptz, uuid, text);
            DROP FUNCTION IF EXISTS turn_candidates(timestamptz);
            DROP FUNCTION IF EXISTS turn_day_facts(uuid, uuid, date);
            RESET ROLE;
            REVOKE CREATE ON SCHEMA public FROM clintra_jobs;
            REVOKE SELECT (turn) ON clinic_message_settings FROM clintra_admin_stats;
            REVOKE SELECT (turn), UPDATE (turn), INSERT (turn) ON clinic_message_settings FROM clintra_admin_features;
            REVOKE SELECT (visit_id, template_key, attempted_at) ON messages FROM clintra_jobs;
            REVOKE SELECT (reason) ON auto_messages FROM clintra_jobs;
            REVOKE SELECT (practitioner_id, date, type, start_time) ON schedule_exceptions FROM clintra_jobs;
            REVOKE SELECT (practitioner_id, location_id, weekday, start_time) ON schedules FROM clintra_jobs;
            REVOKE SELECT (practitioner_id, location_id, date, delay_minutes) ON day_state FROM clintra_jobs;
            REVOKE SELECT (position, arrived_at, started_at, ended_at) ON visits FROM clintra_jobs;
            REVOKE SELECT (org_id, synced_at) ON device_syncs FROM clintra_jobs;
            REVOKE SELECT (location_id, enabled, near_at) ON turn_settings FROM clintra_jobs;
            REVOKE SELECT (turn) ON clinic_message_settings FROM clintra_jobs;
            DROP INDEX messages_visit_id_template_key_index;
            ALTER TABLE auto_messages DROP CONSTRAINT auto_messages_template_key_check;
            ALTER TABLE auto_messages ADD CONSTRAINT auto_messages_template_key_check
                CHECK (template_key IN ('booking_confirmation', 'appointment_reminder')) NOT VALID;
            ALTER TABLE clinic_message_settings DROP COLUMN turn;
            SQL);
    }

    /** messages_enqueue(): 000100's, with the same-day turn link when withTurn. */
    private function enqueue(bool $withTurn): string
    {
        $turnLink = $withTurn ? <<<'SQL'
                    UNION ALL
                    -- A same-day booking the confirmation skips: its link to follow the turn, 2 minutes after it is made.
                    SELECT v.id, v.org_id, v.location_id, v.patient_id, 'turn_link',
                        coalesce(v.scheduled_at, (v.visit_date::timestamp AT TIME ZONE 'Africa/Cairo')), v.created_at
                    FROM visits v JOIN clinic_message_settings s ON s.org_id = v.org_id AND s.enabled AND s.turn
                    LEFT JOIN turn_settings t ON t.location_id = v.location_id
                    WHERE coalesce(t.enabled, true) AND v.status IN ('booked', 'confirmed')
                        AND v.created_at <= p_now - interval '2 minutes' AND v.created_at >= p_now - interval '1 day'
                        AND v.visit_date = (v.created_at AT TIME ZONE 'Africa/Cairo')::date AND v.visit_date = v_local::date
                        AND coalesce(v.scheduled_at, (v.visit_date::timestamp AT TIME ZONE 'Africa/Cairo')) < p_now + interval '3 hours'
            SQL : '';

        return <<<SQL
            CREATE OR REPLACE FUNCTION messages_enqueue(p_now timestamptz) RETURNS integer
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS \$\$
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
            {$turnLink}
                LOOP
                    v_id := gen_random_uuid();
                    INSERT INTO auto_messages (id, org_id, location_id, visit_id, patient_id, template_key, visit_at, booked_at, status, created_at, updated_at)
                    VALUES (v_id, v_row.org_id, v_row.location_id, v_row.id, v_row.patient_id, v_row.template_key, v_row.visit_at, v_row.booked_at,
                        'queued', p_now, p_now)
                    ON CONFLICT (visit_id, template_key, visit_at, booked_at) DO UPDATE
                    SET status = 'queued', reason = NULL, claimed_at = NULL, updated_at = p_now
                    WHERE auto_messages.status = 'skipped' AND auto_messages.reason = 'no_movement'
                RETURNING id INTO v_id;
                    IF FOUND THEN
                        PERFORM auto_message_ledger('auto_messages', v_id);
                        v_count := v_count + 1;
                    END IF;
                END LOOP;
                RETURN v_count;
            END;
            \$\$;
            SQL;
    }

    /**
     * messages_claim(): the confirmation and the reminder as before (10:00 to 21:00); the turn's kinds first (turn_near
     * ahead of everything), from 2 hours before the doctor's start, never 01:00 to 08:00, each read again before it
     * goes. A turn kind returns the day's facts (turn_day_facts) for the worker's own "still near" check.
     */
    private function claim(): string
    {
        return <<<'SQL'
            CREATE OR REPLACE FUNCTION messages_claim(p_now timestamptz, p_token_hash text) RETURNS jsonb
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
            DECLARE
                v_local timestamp := p_now AT TIME ZONE 'Africa/Cairo';
                v_day_open boolean := extract(hour FROM v_local) >= 10 AND extract(hour FROM v_local) < 21;
                v_turn_open boolean := extract(hour FROM v_local) < 1 OR extract(hour FROM v_local) >= 8;
                v_msg record; v_visit record; v_settings record; v_patient record; v_reason text; v_sent integer; v_link uuid;
                v_turn boolean; v_turn_on boolean; v_synced timestamptz; v_facts jsonb; v_passed uuid[] := '{}';
            BEGIN
                IF NOT v_day_open AND NOT v_turn_open THEN RETURN NULL; END IF;
                IF p_token_hash IS NULL OR p_token_hash !~ '^[0-9a-f]{64}$' THEN RETURN NULL; END IF;
                LOOP
                    -- A claim the worker never finished (it died mid-send) may have gone out: never sent twice, it fails as unknown.
                    FOR v_msg IN SELECT id FROM auto_messages WHERE status = 'queued' AND claimed_at < p_now - interval '5 minutes'
                        FOR UPDATE SKIP LOCKED LOOP
                        UPDATE auto_messages SET status = 'failed', reason = 'unknown', updated_at = p_now WHERE id = v_msg.id;
                        PERFORM auto_message_ledger('auto_messages', v_msg.id);
                    END LOOP;
                    SELECT id, org_id, visit_id, patient_id, template_key, visit_at, booked_at INTO v_msg FROM auto_messages
                    WHERE status = 'queued' AND claimed_at IS NULL AND NOT (id = ANY (v_passed))
                        AND CASE WHEN template_key IN ('turn_link', 'turn_near', 'doctor_late') THEN v_turn_open ELSE v_day_open END
                    ORDER BY (template_key = 'turn_near') DESC, (template_key IN ('turn_link', 'doctor_late')) DESC, created_at, id
                    FOR UPDATE SKIP LOCKED LIMIT 1;
                    IF NOT FOUND THEN RETURN NULL; END IF;
                    v_turn := v_msg.template_key IN ('turn_link', 'turn_near', 'doctor_late');
                    SELECT id, status, visit_date, scheduled_at, location_id, practitioner_id, created_by, created_at, position INTO v_visit
                        FROM visits WHERE id = v_msg.visit_id;
                    SELECT enabled, confirmation, reminder, monthly_cap, turn INTO v_settings FROM clinic_message_settings WHERE org_id = v_msg.org_id;
                    SELECT phone, messages_opt_out INTO v_patient FROM patients WHERE id = v_msg.patient_id;
                    SELECT count(*) INTO v_sent FROM auto_messages WHERE org_id = v_msg.org_id AND sent_at IS NOT NULL
                        AND sent_at >= (date_trunc('month', v_local) AT TIME ZONE 'Africa/Cairo');
                    IF v_turn THEN
                        v_turn_on := coalesce((SELECT enabled FROM turn_settings WHERE location_id = v_visit.location_id), true);
                        SELECT max(synced_at) INTO v_synced FROM device_syncs WHERE org_id = v_msg.org_id;
                        v_facts := turn_day_facts(v_visit.practitioner_id, v_visit.location_id, v_visit.visit_date);
                        -- Not yet: more than 2 hours before the doctor's start. Left queued for a later claim, before any check
                        -- that could skip it (an idle clinic hours before its session is not stale yet).
                        IF v_visit.status IN ('booked', 'confirmed') AND v_facts->>'session_start' IS NOT NULL
                            AND p_now < (v_facts->>'session_start')::timestamptz - interval '2 hours' THEN
                            v_passed := v_passed || v_msg.id;
                            CONTINUE;
                        END IF;
                        v_reason := CASE
                            WHEN v_visit.status IN ('arrived', 'in_room', 'completed') THEN 'arrived'
                            WHEN v_visit.status NOT IN ('booked', 'confirmed') OR v_visit.created_at <> v_msg.booked_at
                                OR coalesce(v_visit.scheduled_at, (v_visit.visit_date::timestamp AT TIME ZONE 'Africa/Cairo')) <> v_msg.visit_at
                                OR p_now >= ((v_visit.visit_date + 1)::timestamp + interval '6 hours') AT TIME ZONE 'Africa/Cairo'
                                THEN 'visit_changed'
                            WHEN v_settings.enabled IS NOT TRUE OR v_settings.turn IS NOT TRUE OR NOT v_turn_on THEN 'turned_off'
                            WHEN v_patient.messages_opt_out THEN 'opted_out'
                            WHEN v_patient.phone IS NULL OR v_patient.phone !~ '^\+20[0-9]{10}$' THEN 'no_phone'
                            WHEN v_sent >= v_settings.monthly_cap THEN 'cap_reached'
                            WHEN v_synced IS NULL OR v_synced < p_now - interval '3 minutes' THEN 'stale'
                            WHEN EXISTS (SELECT 1 FROM messages m WHERE m.visit_id = v_visit.id AND m.template_key =
                                    CASE v_msg.template_key WHEN 'turn_link' THEN 'booking_confirmation' ELSE v_msg.template_key END
                                AND m.attempted_at > p_now - interval '30 minutes') THEN 'sent_by_clinic'
                            END;
                    ELSE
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
                    END IF;
                    IF v_reason IS NOT NULL THEN
                        UPDATE auto_messages SET status = 'skipped', reason = v_reason, updated_at = p_now WHERE id = v_msg.id;
                        PERFORM auto_message_ledger('auto_messages', v_msg.id);
                        CONTINUE;
                    END IF;
                    UPDATE auto_messages SET claimed_at = p_now, updated_at = p_now WHERE id = v_msg.id;
                    -- A turn kind's link is made by messages_link() once the worker decides it goes: one it skips leaves none.
                    IF NOT v_turn THEN
                        v_link := gen_random_uuid();
                        INSERT INTO visit_links (id, org_id, visit_id, token_hash, expires_at, created_by, created_at)
                        VALUES (v_link, v_msg.org_id, v_visit.id, p_token_hash,
                            ((v_visit.visit_date + 1)::timestamp + interval '6 hours') AT TIME ZONE 'Africa/Cairo', v_visit.created_by, p_now);
                        -- Devices pull the link too (the weekly report counts it).
                        PERFORM auto_message_ledger('visit_links', v_link);
                    END IF;
                    RETURN jsonb_build_object('id', v_msg.id, 'template_key', v_msg.template_key, 'phone', v_patient.phone,
                        'clinic_name', (SELECT name FROM organizations WHERE id = v_msg.org_id),
                        'doctor_name', (SELECT full_name FROM practitioners WHERE id = v_visit.practitioner_id),
                        'clinic_phone', (SELECT phone FROM locations WHERE id = v_visit.location_id),
                        'visit_date', v_visit.visit_date, 'scheduled_at', v_visit.scheduled_at, 'position', v_visit.position,
                        'visit_id', CASE WHEN v_turn THEN v_visit.id END, 'turn', CASE WHEN v_turn THEN v_facts END);
                END LOOP;
            END;
            $$;
            SQL;
    }

    /** messages_finish(): 000100's; with withSkip, a claimed turn message the worker found no longer near is skipped. */
    private function finish(bool $withSkip): string
    {
        $statuses = $withSkip ? "('sent', 'failed', 'skipped')" : "('sent', 'failed')";
        $reasonFor = $withSkip ? "p->>'status' IN ('failed', 'skipped')" : "p->>'status' = 'failed'";

        return <<<SQL
            CREATE OR REPLACE FUNCTION messages_finish(p_id uuid, p jsonb) RETURNS jsonb
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS \$\$
            BEGIN
                IF p IS NULL OR p->>'status' NOT IN {$statuses}
                    OR (p->>'status' = 'sent' AND coalesce(p->>'provider_message_id', '') !~ '^[A-Za-z0-9._:=+-]{1,200}$')
                    OR ({$reasonFor} AND coalesce(p->>'reason', '') !~ '^[a-z_]{1,40}$') THEN
                    RETURN jsonb_build_object('ok', false, 'reason', 'invalid_payload');
                END IF;
                UPDATE auto_messages SET status = p->>'status', reason = CASE WHEN {$reasonFor} THEN p->>'reason' END,
                    provider_message_id = CASE WHEN p->>'status' = 'sent' THEN p->>'provider_message_id' END,
                    sent_at = CASE WHEN p->>'status' = 'sent' THEN now() END, updated_at = now()
                WHERE id = p_id AND status = 'queued' AND claimed_at IS NOT NULL;
                IF NOT FOUND THEN RETURN jsonb_build_object('ok', false); END IF;
                PERFORM auto_message_ledger('auto_messages', p_id);
                RETURN jsonb_build_object('ok', true);
            END;
            \$\$;
            SQL;
    }

    /** The panel's switch for automatic messages: 000100's, with withTurn an optional ninth argument for the turn's. */
    private function settings(bool $withTurn): string
    {
        $old = 'platform.admin_set_message_settings(uuid, text, uuid, boolean, boolean, boolean, integer, uuid)';
        $new = 'platform.admin_set_message_settings(uuid, text, uuid, boolean, boolean, boolean, integer, uuid, boolean)';
        [$drop, $create] = $withTurn ? [$old, $new] : [$new, $old];
        $turnArgument = $withTurn ? ', p_turn boolean DEFAULT NULL' : '';
        $insertColumns = $withTurn ? ', turn' : '';
        $insertValues = $withTurn ? ', coalesce(p_turn, false)' : '';
        $update = $withTurn ? ', turn = coalesce(p_turn, clinic_message_settings.turn)' : '';
        $logged = $withTurn ? ", 'turn', p_turn" : '';

        return <<<SQL
            DROP FUNCTION IF EXISTS {$drop};
            GRANT CREATE ON SCHEMA platform TO clintra_admin_features;
            SET ROLE clintra_admin_features;
            -- The panel's switch for automatic messages: step-up and the admin log. Never content.
            CREATE FUNCTION platform.admin_set_message_settings(p_session uuid, p_otp text, p_org uuid, p_enabled boolean,
                p_confirmation boolean, p_reminder boolean, p_cap integer, p_log_id uuid{$turnArgument}) RETURNS jsonb
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, platform, pg_temp AS \$\$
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
                        INSERT INTO clinic_message_settings (org_id, enabled, confirmation, reminder, monthly_cap, updated_at{$insertColumns})
                        VALUES (p_org, p_enabled, p_confirmation, p_reminder, p_cap, now(){$insertValues})
                        ON CONFLICT (org_id) DO UPDATE SET enabled = p_enabled, confirmation = p_confirmation,
                            reminder = p_reminder, monthly_cap = p_cap, updated_at = now(){$update};
                    END IF;
                END IF;
                PERFORM platform.admin_log_write(coalesce(p_log_id, gen_random_uuid()), v_admin, 'org.message_settings', v_org, p_org,
                    v_refusal IS NULL, v_refusal, v_state || jsonb_build_object('enabled', p_enabled, 'confirmation', p_confirmation,
                        'reminder', p_reminder, 'cap', p_cap{$logged}), v_ip, v_agent);
                IF v_refusal IS NOT NULL THEN RETURN jsonb_build_object('ok', false, 'reason', v_refusal); END IF;
                RETURN jsonb_build_object('ok', true);
            END;
            \$\$;
            RESET ROLE;
            REVOKE CREATE ON SCHEMA platform FROM clintra_admin_features;
            REVOKE EXECUTE ON FUNCTION {$create} FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION {$create} TO clintra_admin_app;
            SQL;
    }

    /** What the panel shows; with withTurn, the turn's switch too. */
    private function usage(bool $withTurn): string
    {
        $select = $withTurn ? 'enabled, confirmation, reminder, monthly_cap, turn' : 'enabled, confirmation, reminder, monthly_cap';
        $turn = $withTurn ? "'turn', coalesce(v_settings.turn, false)," : '';

        return <<<SQL
            GRANT CREATE ON SCHEMA platform TO clintra_admin_stats;
            SET ROLE clintra_admin_stats;
            CREATE OR REPLACE FUNCTION platform.admin_org_message_usage(p_session uuid, p_org uuid) RETURNS jsonb
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, platform, pg_temp AS \$\$
            DECLARE v_state jsonb := platform.admin_session_actor(p_session, NULL, false); v_settings record;
                v_month timestamptz := date_trunc('month', now() AT TIME ZONE 'Africa/Cairo') AT TIME ZONE 'Africa/Cairo';
            BEGIN
                IF v_state->>'reason' IS NOT NULL OR p_org IS NULL THEN RETURN jsonb_build_object('ok', false); END IF;
                SELECT {$select} INTO v_settings FROM clinic_message_settings WHERE org_id = p_org;
                RETURN jsonb_build_object('ok', true, 'enabled', coalesce(v_settings.enabled, false),
                    'confirmation', coalesce(v_settings.confirmation, false), 'reminder', coalesce(v_settings.reminder, false), {$turn}
                    'monthly_cap', coalesce(v_settings.monthly_cap, 300),
                    'month_sent', (SELECT count(*) FROM auto_messages WHERE org_id = p_org AND sent_at >= v_month));
            END;
            \$\$;
            RESET ROLE;
            REVOKE CREATE ON SCHEMA platform FROM clintra_admin_stats;
            SQL;
    }

    /** A function as 000100 made it, with 000103's link expiry (for down()). */
    private function previous(string $function): string
    {
        $source = file_get_contents(database_path('migrations/2026_09_12_000100_add_auto_messages.php'));
        if (preg_match('/CREATE FUNCTION '.$function.'\(.*?\n\s*\$\$;/s', $source, $match) !== 1) {
            throw new RuntimeException("000100: {$function} not found");
        }
        $sql = str_replace('CREATE FUNCTION', 'CREATE OR REPLACE FUNCTION', $match[0]);

        return str_replace("((v_visit.visit_date + 1)::timestamp AT TIME ZONE 'Africa/Cairo') - interval '1 millisecond'",
            "((v_visit.visit_date + 1)::timestamp + interval '6 hours') AT TIME ZONE 'Africa/Cairo'", $sql);
    }
};

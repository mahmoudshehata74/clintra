<?php

use App\Support\Migrations\EnablesRowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The live turn (local/build TURN.md, part 2; screens 33 and 35).
 *
 * - `turn_settings` (synced, owner only): per branch, whether the patient's
 *   link follows the turn on the visit's day (default on) and at how many
 *   ahead the patient is told (1 to 4, default 4). No row reads as the
 *   defaults. Org-wide RLS; clintra_app never deletes one.
 * - `device_syncs` (server only): when each clinic device last pulled, at
 *   most once a minute (SyncPullController); support sessions are left out.
 *   The page says how fresh the clinic's numbers are from it.
 * - `visit_responses.response` gains `on_way` ("أنا في الطريق").
 * - A link lives until 06:00 Cairo on the day after its visit (evening
 *   clinics run late): the applier's rule, messages_claim() and link_page()
 *   together, with the device's linkExpiry.
 * - link_page() stays the only way in (clintra_links). With the branch's
 *   turn on and the visit's day running, it stays alive through arrived, in
 *   the room and completed, and returns the turn's inputs: the day's visits
 *   of that doctor at that branch, anonymous (status, position and times
 *   only: no ids, no names, no services), which one is the patient's, the
 *   delay, the session's start, the doctor's median there over 30 days and
 *   the clinic's last sync (any of its devices: one often serves every branch). PHP computes (App\Support\Turn\TurnCalculator).
 *   Off, it behaves as before.
 */
return new class extends Migration
{
    use EnablesRowLevelSecurity;

    /** The columns a device changes (SyncedFixedColumnsTest reads this list). */
    public const WRITABLE = ['enabled', 'near_at', 'updated_at', 'updated_by'];

    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE turn_settings (
                id uuid PRIMARY KEY,
                org_id uuid NOT NULL REFERENCES organizations (id) ON DELETE RESTRICT,
                location_id uuid NOT NULL,
                enabled boolean NOT NULL DEFAULT true,
                near_at smallint NOT NULL DEFAULT 4,
                updated_by uuid NOT NULL,
                updated_at timestamptz NOT NULL,
                rev integer NOT NULL DEFAULT 1,
                CONSTRAINT turn_settings_id_org_id_unique UNIQUE (id, org_id),
                CONSTRAINT turn_settings_location_id_unique UNIQUE (location_id),
                CONSTRAINT turn_settings_location_id_foreign FOREIGN KEY (location_id, org_id) REFERENCES locations (id, org_id) ON DELETE RESTRICT,
                CONSTRAINT turn_settings_updated_by_foreign FOREIGN KEY (updated_by, org_id) REFERENCES memberships (id, org_id) ON DELETE RESTRICT,
                CONSTRAINT turn_settings_near_at_check CHECK (near_at BETWEEN 1 AND 4)
            );
            CREATE INDEX turn_settings_org_id_index ON turn_settings (org_id);
            CREATE INDEX turn_settings_updated_by_index ON turn_settings (updated_by);
            CREATE TRIGGER turn_settings_enforce_rev BEFORE INSERT OR UPDATE ON turn_settings
                FOR EACH ROW EXECUTE FUNCTION enforce_row_rev();

            CREATE TABLE device_syncs (
                device_id uuid PRIMARY KEY,
                org_id uuid NOT NULL REFERENCES organizations (id) ON DELETE RESTRICT,
                location_id uuid NOT NULL,
                synced_at timestamptz NOT NULL,
                CONSTRAINT device_syncs_device_id_foreign FOREIGN KEY (device_id, org_id) REFERENCES device (id, org_id) ON DELETE CASCADE,
                CONSTRAINT device_syncs_location_id_foreign FOREIGN KEY (location_id, org_id) REFERENCES locations (id, org_id) ON DELETE RESTRICT
            );
            CREATE INDEX device_syncs_org_id_index ON device_syncs (org_id);
            CREATE INDEX device_syncs_location_id_synced_at_index ON device_syncs (location_id, synced_at DESC);

            ALTER TABLE visit_responses DROP CONSTRAINT visit_responses_response_check;
            ALTER TABLE visit_responses ADD CONSTRAINT visit_responses_response_check CHECK (response IN ('coming', 'postpone', 'on_way'));
            SQL);

        foreach (['turn_settings', 'device_syncs'] as $table) {
            $this->enableRowLevelSecurity($table);
            DB::statement("CREATE POLICY {$table}_scope ON {$table} USING (org_id = current_org()) WITH CHECK (org_id = current_org())");
            DB::statement("REVOKE UPDATE, DELETE ON {$table} FROM clintra_app");
        }
        DB::statement('GRANT UPDATE ('.implode(', ', self::WRITABLE).') ON turn_settings TO clintra_app');
        DB::statement('GRANT UPDATE (synced_at) ON device_syncs TO clintra_app');

        DB::unprepared(<<<'SQL'
            GRANT SELECT (location_id, enabled, near_at) ON turn_settings TO clintra_links;
            GRANT SELECT (org_id, synced_at) ON device_syncs TO clintra_links;
            GRANT SELECT (practitioner_id, position, arrived_at, started_at, ended_at) ON visits TO clintra_links;
            GRANT SELECT (practitioner_id, location_id, date, delay_minutes) ON day_state TO clintra_links;
            GRANT SELECT (practitioner_id, location_id, weekday, start_time) ON schedules TO clintra_links;
            GRANT SELECT (practitioner_id, date, type, start_time) ON schedule_exceptions TO clintra_links;
            GRANT CREATE ON SCHEMA public TO clintra_links;
            SET ROLE clintra_links;
            SQL);
        DB::unprepared($this->linkPage(withTurn: true));
        DB::unprepared($this->linkRespond(['coming', 'postpone', 'on_way']));
        DB::unprepared(<<<'SQL'
            RESET ROLE;
            REVOKE CREATE ON SCHEMA public FROM clintra_links;
            SQL);
        DB::unprepared($this->messagesClaimExpiry("((v_visit.visit_date + 1)::timestamp + interval '6 hours') AT TIME ZONE 'Africa/Cairo'"));
    }

    public function down(): void
    {
        DB::unprepared($this->messagesClaimExpiry("((v_visit.visit_date + 1)::timestamp AT TIME ZONE 'Africa/Cairo') - interval '1 millisecond'"));
        DB::unprepared('GRANT CREATE ON SCHEMA public TO clintra_links; SET ROLE clintra_links;');
        DB::unprepared($this->linkRespond(['coming', 'postpone']));
        DB::unprepared($this->linkPage(withTurn: false));
        DB::unprepared(<<<'SQL'
            RESET ROLE;
            REVOKE CREATE ON SCHEMA public FROM clintra_links;
            REVOKE SELECT (practitioner_id, date, type, start_time) ON schedule_exceptions FROM clintra_links;
            REVOKE SELECT (practitioner_id, location_id, weekday, start_time) ON schedules FROM clintra_links;
            REVOKE SELECT (practitioner_id, location_id, date, delay_minutes) ON day_state FROM clintra_links;
            REVOKE SELECT (practitioner_id, position, arrived_at, started_at, ended_at) ON visits FROM clintra_links;
            -- Answers already given stay; only new ones are held to the shorter list (an owner's DELETE sees no row under FORCE).
            ALTER TABLE visit_responses DROP CONSTRAINT visit_responses_response_check;
            ALTER TABLE visit_responses ADD CONSTRAINT visit_responses_response_check CHECK (response IN ('coming', 'postpone')) NOT VALID;
            DROP TABLE device_syncs;
            DROP TABLE turn_settings;
            SQL);
    }

    /**
     * link_page(): before this migration's turn (withTurn false), as 000099 made it. With it: the same facts, alive
     * on the visit's day through arrived, in the room and completed while the branch's turn is on, until 06:00 the
     * next morning, and a `turn` object of the day's anonymous rows.
     */
    private function linkPage(bool $withTurn): string
    {
        if (! $withTurn) {
            return <<<'SQL'
                CREATE OR REPLACE FUNCTION link_page(p_token_hash text) RETURNS jsonb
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
                SQL;
        }

        return <<<'SQL'
            CREATE OR REPLACE FUNCTION link_page(p_token_hash text) RETURNS jsonb
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
            DECLARE
                v_link record; v_visit record; v_clinic text; v_branch text; v_phone text; v_latest text;
                v_turn_on boolean := true; v_near_at integer := 4; v_today date := (now() AT TIME ZONE 'Africa/Cairo')::date;
                v_on_day boolean; v_ends timestamptz; v_turn jsonb := NULL; v_rows jsonb; v_mine integer;
                v_start time; v_exception record; v_delay integer; v_median numeric; v_count integer; v_synced timestamptz;
            BEGIN
                IF p_token_hash IS NULL OR p_token_hash !~ '^[0-9a-f]{64}$' THEN
                    RETURN jsonb_build_object('state', 'gone');
                END IF;
                SELECT id, org_id, visit_id, expires_at, created_at INTO v_link FROM visit_links WHERE token_hash = p_token_hash;
                IF NOT FOUND THEN RETURN jsonb_build_object('state', 'gone'); END IF;
                SELECT id, location_id, practitioner_id, status, visit_date, scheduled_at, created_at INTO v_visit
                    FROM visits WHERE id = v_link.visit_id;
                SELECT name INTO v_clinic FROM organizations WHERE id = v_link.org_id;
                SELECT name, phone INTO v_branch, v_phone FROM locations WHERE id = v_visit.location_id;
                SELECT enabled, near_at INTO v_turn_on, v_near_at FROM turn_settings WHERE location_id = v_visit.location_id;
                v_turn_on := coalesce(v_turn_on, true);
                v_near_at := coalesce(v_near_at, 4);
                -- The visit's day runs from its midnight to 06:00 the next morning, Cairo time.
                v_ends := ((v_visit.visit_date + 1)::timestamp + interval '6 hours') AT TIME ZONE 'Africa/Cairo';
                v_on_day := now() >= (v_visit.visit_date::timestamp AT TIME ZONE 'Africa/Cairo') AND now() < v_ends;
                -- A slot booked again for someone else keeps its visit row: a link made before the current booking is gone.
                IF v_link.expires_at <= now() OR v_link.created_at < v_visit.created_at
                    OR NOT (v_visit.status IN ('booked', 'confirmed')
                        OR (v_turn_on AND v_on_day AND v_visit.status IN ('arrived', 'in_room', 'completed')))
                    OR (v_turn_on AND now() >= v_ends) OR (NOT v_turn_on AND v_visit.visit_date < v_today) THEN
                    RETURN jsonb_build_object('state', 'gone', 'clinic_name', v_clinic, 'branch_name', v_branch, 'clinic_phone', v_phone);
                END IF;
                SELECT response INTO v_latest FROM visit_responses WHERE visit_id = v_visit.id AND created_at >= v_visit.created_at
                    ORDER BY created_at DESC, id DESC LIMIT 1;
                IF v_turn_on AND v_on_day THEN
                    -- The day's visits of that doctor at that branch, anonymous, in a fixed order; which one is the patient's.
                    SELECT jsonb_agg(jsonb_build_object('status', status, 'position', position, 'scheduled_at', scheduled_at, 'arrived_at', arrived_at,
                            'started_at', started_at, 'ended_at', ended_at) ORDER BY id),
                        (array_agg(n ORDER BY id) FILTER (WHERE id = v_visit.id))[1]
                        INTO v_rows, v_mine
                        FROM (SELECT id, status, position, scheduled_at, arrived_at, started_at, ended_at, (row_number() OVER (ORDER BY id) - 1)::integer AS n
                            FROM visits WHERE practitioner_id = v_visit.practitioner_id AND location_id = v_visit.location_id
                                AND visit_date = v_visit.visit_date) day;
                    -- The session's start: the weekday's hours at that branch, a closure leaving none, shifted hours their own.
                    SELECT type, start_time INTO v_exception FROM schedule_exceptions
                        WHERE practitioner_id = v_visit.practitioner_id AND date = v_visit.visit_date LIMIT 1;
                    SELECT start_time INTO v_start FROM schedules WHERE practitioner_id = v_visit.practitioner_id
                        AND location_id = v_visit.location_id AND weekday = extract(dow FROM v_visit.visit_date)::integer;
                    IF v_exception.type = 'closed' THEN
                        v_start := NULL;
                    ELSIF v_exception.type = 'shifted' AND v_exception.start_time IS NOT NULL THEN
                        v_start := v_exception.start_time;
                    END IF;
                    SELECT delay_minutes INTO v_delay FROM day_state WHERE practitioner_id = v_visit.practitioner_id
                        AND location_id = v_visit.location_id AND date = v_visit.visit_date;
                    SELECT percentile_cont(0.5) WITHIN GROUP (ORDER BY extract(epoch FROM ended_at - started_at) / 60), count(*)
                        INTO v_median, v_count FROM visits
                        WHERE practitioner_id = v_visit.practitioner_id AND location_id = v_visit.location_id AND status = 'completed'
                            AND visit_date >= v_visit.visit_date - 30 AND visit_date < v_visit.visit_date
                            AND started_at IS NOT NULL AND ended_at IS NOT NULL;
                    -- The clinic's freshness: a device registered at one branch often serves the others too.
                    SELECT max(synced_at) INTO v_synced FROM device_syncs WHERE org_id = v_link.org_id;
                    v_turn := jsonb_build_object('near_at', v_near_at, 'mode', CASE WHEN v_visit.scheduled_at IS NULL THEN 'queue' ELSE 'slots' END,
                        'delay_minutes', coalesce(v_delay, 0),
                        'session_start', CASE WHEN v_start IS NULL THEN NULL ELSE (v_visit.visit_date + v_start) AT TIME ZONE 'Africa/Cairo' END,
                        'history_median', v_median, 'history_count', v_count, 'synced_at', v_synced, 'visits', coalesce(v_rows, '[]'), 'mine', v_mine);
                END IF;
                RETURN jsonb_build_object('state', 'ok', 'clinic_name', v_clinic, 'branch_name', v_branch, 'clinic_phone', v_phone,
                    'visit_date', v_visit.visit_date, 'scheduled_at', v_visit.scheduled_at, 'response', v_latest, 'turn', v_turn);
            END;
            $$;
            SQL;
    }

    /** link_respond() as 000101 made it, with the answers it takes. */
    private function linkRespond(array $answers): string
    {
        $list = "'".implode("', '", $answers)."'";

        return <<<SQL
            CREATE OR REPLACE FUNCTION link_respond(p_token_hash text, p_response text) RETURNS jsonb
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS \$\$
            DECLARE v_page jsonb := link_page(p_token_hash); v_link record; v_id uuid := gen_random_uuid(); v_now timestamptz := now(); v_latest text;
            BEGIN
                IF v_page->>'state' <> 'ok' THEN RETURN v_page; END IF;
                IF p_response IS NULL OR p_response NOT IN ({$list}) THEN
                    RETURN v_page || jsonb_build_object('invalid', true);
                END IF;
                SELECT id, org_id, visit_id, created_by INTO v_link FROM visit_links WHERE token_hash = p_token_hash;
                -- The clinic's sync sequence lock, as every ledger writer takes it: a pull never passes a push still open.
                PERFORM pg_advisory_xact_lock(hashtextextended('sync_seq:' || v_link.org_id::text, 0));
                -- The same answer as the latest one (read again under the lock) changes nothing.
                SELECT r.response INTO v_latest FROM visit_responses r JOIN visits v ON v.id = r.visit_id
                    WHERE r.visit_id = v_link.visit_id AND r.created_at >= v.created_at ORDER BY r.created_at DESC, r.id DESC LIMIT 1;
                IF v_latest IS NOT DISTINCT FROM p_response THEN
                    RETURN v_page || jsonb_build_object('response', p_response);
                END IF;
                INSERT INTO visit_responses (id, org_id, visit_id, link_id, response, created_at)
                VALUES (v_id, v_link.org_id, v_link.visit_id, v_link.id, p_response, v_now);
                INSERT INTO sync_ledger (op_id, org_id, entity, entity_id, rev, actor_membership_id, device_id, applied_at, client_created_at)
                VALUES (gen_random_uuid(), v_link.org_id, 'visit_responses', v_id, 1, v_link.created_by, NULL, v_now, v_now);
                RETURN v_page || jsonb_build_object('response', p_response);
            END;
            \$\$;
            SQL;
    }

    /** messages_claim()'s link expiry, replaced in its stored body (the rest of 000100's body is unchanged). */
    private function messagesClaimExpiry(string $expiry): string
    {
        $body = DB::selectOne("SELECT pg_get_functiondef('messages_claim(timestamptz, text)'::regprocedure) AS def")->def;
        $replaced = preg_replace('/(VALUES \(v_link, v_msg\.org_id, v_visit\.id, p_token_hash,\s*)(.*?)(, v_visit\.created_by, p_now\);)/s', '${1}'.$expiry.'${3}', $body, 1, $count);
        if ($count !== 1) {
            throw new RuntimeException('messages_claim: the link expiry was not found');
        }

        return "GRANT CREATE ON SCHEMA public TO clintra_jobs;\nSET ROLE clintra_jobs;\n{$replaced};\nRESET ROLE;\nREVOKE CREATE ON SCHEMA public FROM clintra_jobs;";
    }
};

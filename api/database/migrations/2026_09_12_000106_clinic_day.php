<?php

use App\Support\Migrations\FunctionDefinitionPatch;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The clinic's day ends at 06:00 Cairo (START-5), in SQL as in PHP
 * (App\Support\ClinicDay) and on the device (web/src/domain/time.ts), held
 * together by contract/clinic-day-cases.json.
 *
 * - clinic_day(timestamptz): the clinic day of an instant, on the Cairo wall
 *   clock (on the night the clocks change, 06:00 still starts the day).
 * - clinic_time(date, time): the instant of a clock time on a clinic day,
 *   00:00 to 05:59 on the next calendar date.
 * - link_page(): the visit's day is its clinic day (the turn is live from
 *   its 06:00, not its midnight), and a session starting after midnight
 *   starts on the next calendar date; turn_day_facts() the same.
 * - turn_candidates(): the doctors' days of the clinic day, instead of
 *   today's and, before 06:00, yesterday's.
 * - messages_enqueue()'s same-day turn link and messages_claim()'s "the
 *   reminder is too late" read the clinic day.
 * - The worker's window: the turn's messages still never go out between
 *   01:00 and 08:00, except, before 06:00, for a visit whose session is still
 *   running (an evening clinic open until 03:00): turn_session_running().
 * - The turn's session start, with two sessions of the doctor that weekday
 *   at that branch, is the first in the clinic day's order (06:00 first).
 * clinic_day() and clinic_time() may be run by the two function roles whose
 * functions call them (clintra_links, clintra_jobs), not by PUBLIC.
 * Unchanged and calendar: the 18:00 reminder for the day before, the monthly
 * caps, the 01:00 to 08:00 quiet hours. An existing row keeps its visit_date.
 */
return new class extends Migration
{
    /** [owner role, signature, [before => after]] */
    private function patches(): array
    {
        return [
            ['clintra_links', 'public.link_page(text)', [
                "v_today date := (now() AT TIME ZONE 'Africa/Cairo')::date;" => 'v_today date := clinic_day(now());',
                "-- The visit's day runs from its midnight to 06:00 the next morning, Cairo time." => "-- The visit's day is its clinic day: from its 06:00 to 06:00 the next morning, Cairo time.",
                "v_on_day := now() >= (v_visit.visit_date::timestamp AT TIME ZONE 'Africa/Cairo') AND now() < v_ends;" => 'v_on_day := clinic_day(now()) = v_visit.visit_date;',
                "ELSE (v_visit.visit_date + v_start) AT TIME ZONE 'Africa/Cairo' END," => 'ELSE clinic_time(v_visit.visit_date, v_start) END,',
                'AND location_id = v_visit.location_id AND weekday = extract(dow FROM v_visit.visit_date)::integer;'
                    => "AND location_id = v_visit.location_id AND weekday = extract(dow FROM v_visit.visit_date)::integer ORDER BY start_time < time '06:00', start_time LIMIT 1;",
            ]],
            ['clintra_jobs', 'public.turn_day_facts(uuid, uuid, date)', [
                "ELSE (p_day + v_start) AT TIME ZONE 'Africa/Cairo' END," => 'ELSE clinic_time(p_day, v_start) END,',
                'AND weekday = extract(dow FROM p_day)::integer;' => "AND weekday = extract(dow FROM p_day)::integer ORDER BY start_time < time '06:00', start_time LIMIT 1;",
            ]],
            ['clintra_jobs', 'public.turn_candidates(timestamptz)', [
                'AND (v.visit_date = v_local::date OR (extract(hour FROM v_local) < 6 AND v.visit_date = v_local::date - 1))' => 'AND v.visit_date = clinic_day(p_now)',
            ]],
            ['clintra_jobs', 'public.messages_enqueue(timestamptz)', [
                "AND v.visit_date = (v.created_at AT TIME ZONE 'Africa/Cairo')::date AND v.visit_date = v_local::date" => 'AND v.visit_date = clinic_day(v.created_at) AND v.visit_date = clinic_day(p_now)',
            ]],
            ['clintra_jobs', 'public.messages_claim(timestamptz, text)', [
                "WHEN v_msg.template_key = 'appointment_reminder' AND v_local::date >= v_visit.visit_date THEN 'too_late'" => "WHEN v_msg.template_key = 'appointment_reminder' AND clinic_day(p_now) >= v_visit.visit_date THEN 'too_late'",
                'IF NOT v_day_open AND NOT v_turn_open THEN RETURN NULL; END IF;' => 'IF NOT v_day_open AND NOT v_turn_open AND extract(hour FROM v_local) >= 6 THEN RETURN NULL; END IF;',
                "AND CASE WHEN template_key IN ('turn_link', 'turn_near', 'doctor_late') THEN v_turn_open ELSE v_day_open END"
                    => "AND CASE WHEN template_key IN ('turn_link', 'turn_near', 'doctor_late') THEN (v_turn_open OR (extract(hour FROM v_local) < 6 AND turn_session_running(visit_id, p_now))) ELSE v_day_open END",
            ]],
        ];
    }

    public function up(): void
    {
        // Functions outlive migrate:fresh's dropped tables: start from none.
        DB::unprepared(<<<'SQL'
            DROP FUNCTION IF EXISTS turn_session_running(uuid, timestamptz);
            DROP FUNCTION IF EXISTS clinic_time(date, time);
            DROP FUNCTION IF EXISTS clinic_day(timestamptz);
            -- The clinic day of an instant: its Cairo date, or the date before from 00:00 to 05:59 (wall clock).
            -- No SET clause and only pg_catalog, qualified: Postgres can inline it into the query that calls it.
            CREATE FUNCTION clinic_day(p_at timestamptz) RETURNS date
            LANGUAGE sql STABLE PARALLEL SAFE AS $$
                SELECT (pg_catalog.timezone('Africa/Cairo', p_at) - interval '6 hours')::date
            $$;
            -- The instant of a clock time on a clinic day: 00:00 to 05:59 are on the next calendar date.
            CREATE FUNCTION clinic_time(p_day date, p_time time) RETURNS timestamptz
            LANGUAGE sql STABLE PARALLEL SAFE AS $$
                SELECT pg_catalog.timezone('Africa/Cairo', (CASE WHEN p_time < time '06:00' THEN p_day + 1 ELSE p_day END) + p_time)
            $$;
            REVOKE EXECUTE ON FUNCTION clinic_day(timestamptz), clinic_time(date, time) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION clinic_day(timestamptz), clinic_time(date, time) TO clintra_links, clintra_jobs;
            GRANT SELECT (end_time) ON schedules TO clintra_jobs;
            GRANT SELECT (end_time) ON schedule_exceptions TO clintra_jobs;
            SQL);
        $this->asOwner('clintra_jobs', fn () => DB::unprepared(<<<'SQL'
            -- Whether a visit's session is still running at p_now, on the visit's clinic day: that day's own hours, else
            -- its weekday's at its branch (any of them); a closed day has none. An end of 06:00 is the next morning's.
            CREATE FUNCTION turn_session_running(p_visit uuid, p_now timestamptz) RETURNS boolean
            LANGUAGE sql STABLE SET search_path = public, pg_temp AS $$
                SELECT EXISTS (
                    SELECT 1 FROM visits v
                    LEFT JOIN schedule_exceptions e ON e.practitioner_id = v.practitioner_id AND e.date = v.visit_date
                    CROSS JOIN LATERAL (
                        SELECT e.end_time AS ends WHERE e.type = 'shifted' AND e.start_time IS NOT NULL AND e.end_time IS NOT NULL
                        UNION ALL
                        SELECT r.end_time FROM schedules r WHERE (e.type IS NULL OR e.type NOT IN ('closed', 'shifted'))
                            AND r.practitioner_id = v.practitioner_id AND r.location_id = v.location_id
                            AND r.weekday = extract(dow FROM v.visit_date)::integer
                    ) h
                    WHERE v.id = p_visit AND v.visit_date = clinic_day(p_now)
                        AND p_now < CASE WHEN h.ends = time '06:00' THEN clinic_time(v.visit_date + 1, time '06:00')
                            ELSE clinic_time(v.visit_date, h.ends) END)
            $$;
            REVOKE EXECUTE ON FUNCTION turn_session_running(uuid, timestamptz) FROM PUBLIC;
            SQL));

        foreach ($this->patches() as [$role, $signature, $changes]) {
            $this->asOwner($role, fn () => FunctionDefinitionPatch::run($signature, $changes));
        }
    }

    public function down(): void
    {
        foreach (array_reverse($this->patches()) as [$role, $signature, $changes]) {
            $this->asOwner($role, fn () => FunctionDefinitionPatch::run($signature, array_flip($changes)));
        }
        DB::unprepared(<<<'SQL'
            DROP FUNCTION turn_session_running(uuid, timestamptz);
            REVOKE SELECT (end_time) ON schedule_exceptions FROM clintra_jobs;
            REVOKE SELECT (end_time) ON schedules FROM clintra_jobs;
            DROP FUNCTION clinic_time(date, time);
            DROP FUNCTION clinic_day(timestamptz);
            SQL);
    }

    /** CREATE OR REPLACE as the function's own role, which needs CREATE on the schema for it. */
    private function asOwner(string $role, Closure $patch): void
    {
        DB::unprepared("GRANT CREATE ON SCHEMA public TO {$role}; SET ROLE {$role};");
        $patch();
        DB::unprepared("RESET ROLE; REVOKE CREATE ON SCHEMA public FROM {$role};");
    }
};

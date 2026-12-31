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
            ]],
            ['clintra_jobs', 'public.turn_day_facts(uuid, uuid, date)', [
                "ELSE (p_day + v_start) AT TIME ZONE 'Africa/Cairo' END," => 'ELSE clinic_time(p_day, v_start) END,',
            ]],
            ['clintra_jobs', 'public.turn_candidates(timestamptz)', [
                'AND (v.visit_date = v_local::date OR (extract(hour FROM v_local) < 6 AND v.visit_date = v_local::date - 1))' => 'AND v.visit_date = clinic_day(p_now)',
            ]],
            ['clintra_jobs', 'public.messages_enqueue(timestamptz)', [
                "AND v.visit_date = (v.created_at AT TIME ZONE 'Africa/Cairo')::date AND v.visit_date = v_local::date" => 'AND v.visit_date = clinic_day(v.created_at) AND v.visit_date = clinic_day(p_now)',
            ]],
            ['clintra_jobs', 'public.messages_claim(timestamptz, text)', [
                "WHEN v_msg.template_key = 'appointment_reminder' AND v_local::date >= v_visit.visit_date THEN 'too_late'" => "WHEN v_msg.template_key = 'appointment_reminder' AND clinic_day(p_now) >= v_visit.visit_date THEN 'too_late'",
            ]],
        ];
    }

    public function up(): void
    {
        // Functions outlive migrate:fresh's dropped tables: start from none.
        DB::unprepared(<<<'SQL'
            DROP FUNCTION IF EXISTS clinic_time(date, time);
            DROP FUNCTION IF EXISTS clinic_day(timestamptz);
            -- The clinic day of an instant: its Cairo date, or the date before from 00:00 to 05:59 (wall clock).
            CREATE FUNCTION clinic_day(p_at timestamptz) RETURNS date
            LANGUAGE sql STABLE PARALLEL SAFE SET search_path = pg_catalog, pg_temp AS $$
                SELECT ((p_at AT TIME ZONE 'Africa/Cairo') - interval '6 hours')::date
            $$;
            -- The instant of a clock time on a clinic day: 00:00 to 05:59 are on the next calendar date.
            CREATE FUNCTION clinic_time(p_day date, p_time time) RETURNS timestamptz
            LANGUAGE sql STABLE PARALLEL SAFE SET search_path = pg_catalog, pg_temp AS $$
                SELECT ((CASE WHEN p_time < time '06:00' THEN p_day + 1 ELSE p_day END) + p_time) AT TIME ZONE 'Africa/Cairo'
            $$;
            SQL);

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

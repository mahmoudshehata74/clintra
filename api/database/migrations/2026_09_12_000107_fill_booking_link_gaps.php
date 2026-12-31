<?php

use App\Support\Migrations\FunctionDefinitionPatch;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const BLOCKER = 'booking_link_blocker(uuid, uuid, timestamptz, timestamptz, timestamptz, text, boolean)';

    /** @return array<string, array<string, string>> */
    private function patches(): array
    {
        return [
            'public.messages_enqueue(timestamptz)' => [
                <<<'SQL'
                AND coalesce(v.scheduled_at, (v.visit_date::timestamp AT TIME ZONE 'Africa/Cairo')) >= p_now + interval '3 hours'
                SQL => <<<'SQL'
                AND coalesce(v.scheduled_at, (v.visit_date::timestamp AT TIME ZONE 'Africa/Cairo')) >= p_now + interval '3 hours'
                AND booking_link_blocker(v.id, v.patient_id, coalesce(v.scheduled_at, v.visit_date::timestamp AT TIME ZONE 'Africa/Cairo'),
                    v.created_at, p_now, 'booking_confirmation', s.confirmation) IS NULL
                SQL,
                "-- A same-day booking the confirmation skips: its link to follow the turn, 2 minutes after it is made."
                    => '-- A booking on its clinic day whose confirmation cannot cover its link.',
                <<<'SQL'
                AND v.created_at <= p_now - interval '2 minutes' AND v.created_at >= p_now - interval '1 day'
                            AND v.visit_date = clinic_day(v.created_at) AND v.visit_date = clinic_day(p_now)
                            AND coalesce(v.scheduled_at, (v.visit_date::timestamp AT TIME ZONE 'Africa/Cairo')) < p_now + interval '3 hours'
                SQL => <<<'SQL'
                AND v.created_at <= p_now - interval '2 minutes' AND v.visit_date = clinic_day(p_now)
                AND booking_link_blocker(v.id, v.patient_id, coalesce(v.scheduled_at, v.visit_date::timestamp AT TIME ZONE 'Africa/Cairo'),
                    v.created_at, p_now, 'turn_link', s.confirmation) IS NULL
                SQL,
            ],
            'public.messages_claim(timestamptz, text)' => [
                "OR p_now >= ((v_visit.visit_date + 1)::timestamp + interval '6 hours') AT TIME ZONE 'Africa/Cairo'"
                    => <<<'SQL'
                    OR p_now >= ((v_visit.visit_date + 1)::timestamp + interval '6 hours') AT TIME ZONE 'Africa/Cairo'
                    OR (v_msg.template_key = 'turn_link' AND v_visit.visit_date <> clinic_day(p_now))
                    SQL,
                <<<'SQL'
                WHEN EXISTS (SELECT 1 FROM messages m WHERE m.visit_id = v_visit.id AND m.template_key =
                                        CASE v_msg.template_key WHEN 'turn_link' THEN 'booking_confirmation' ELSE v_msg.template_key END
                                    AND m.attempted_at > p_now - interval '30 minutes') THEN 'sent_by_clinic'
                SQL => <<<'SQL'
                WHEN v_msg.template_key <> 'turn_link' AND EXISTS (SELECT 1 FROM messages m
                    WHERE m.visit_id = v_visit.id AND m.template_key = v_msg.template_key
                    AND m.attempted_at > p_now - interval '30 minutes') THEN 'sent_by_clinic'
                SQL,
                'IF v_reason IS NOT NULL THEN' => <<<'SQL'
                IF v_reason IS NULL AND v_msg.template_key IN ('booking_confirmation', 'turn_link') THEN
                    -- The two kinds have separate queue rows. Only one worker can claim a link for this visit at a time.
                    IF NOT pg_try_advisory_xact_lock(hashtextextended('booking_link:' || v_msg.visit_id::text, 0)) THEN
                        v_passed := v_passed || v_msg.id;
                        CONTINUE;
                    END IF;
                    v_reason := booking_link_blocker(v_msg.visit_id, v_msg.patient_id, v_msg.visit_at, v_msg.booked_at,
                        p_now, v_msg.template_key, v_settings.confirmation);
                    IF v_reason = 'link_pending' THEN
                        v_passed := v_passed || v_msg.id;
                        CONTINUE;
                    END IF;
                END IF;
                IF v_reason IS NOT NULL THEN
                SQL,
            ],
        ];
    }

    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            GRANT SELECT (patient_id, marked_sent_at) ON messages TO clintra_jobs;
            GRANT CREATE ON SCHEMA public TO clintra_jobs;
            SET ROLE clintra_jobs;

            CREATE OR REPLACE FUNCTION booking_link_blocker(p_visit uuid, p_patient uuid, p_visit_at timestamptz,
                p_booked_at timestamptz, p_now timestamptz, p_kind text, p_confirmation boolean) RETURNS text
            LANGUAGE plpgsql STABLE SET search_path = public, pg_temp AS $$
            DECLARE
                v_other record;
                v_local timestamp := p_now AT TIME ZONE 'Africa/Cairo';
                v_open timestamp := date_trunc('day', v_local) + interval '10 hours';
                v_earliest timestamptz;
            BEGIN
                -- Freed slots may reuse a visit ID. Only messages for the current patient and booking count.
                IF EXISTS (SELECT 1 FROM messages m WHERE m.visit_id = p_visit AND m.patient_id = p_patient
                    AND m.template_key = 'booking_confirmation' AND m.attempted_at >= p_booked_at AND m.marked_sent_at IS NOT NULL) THEN
                    RETURN 'sent_by_clinic';
                END IF;

                SELECT status, claimed_at, sent_at, reason INTO v_other FROM auto_messages
                WHERE visit_id = p_visit AND visit_at = p_visit_at AND booked_at = p_booked_at
                    AND template_key = CASE p_kind WHEN 'turn_link' THEN 'booking_confirmation' ELSE 'turn_link' END;
                -- A worker that stopped during a send may have delivered the link.
                IF v_other.sent_at IS NOT NULL OR v_other.reason = 'unknown' THEN RETURN 'link_already_sent'; END IF;
                IF v_other.status = 'queued' AND v_other.claimed_at IS NOT NULL THEN RETURN 'link_pending'; END IF;

                IF p_kind = 'turn_link' AND p_confirmation IS TRUE AND (v_other.status = 'queued'
                    OR (v_other.status IS NULL AND p_booked_at >= p_now - interval '1 day')) THEN
                    IF extract(hour FROM v_local) >= 21 THEN v_open := v_open + interval '1 day'; END IF;
                    v_earliest := greatest(p_now, v_open AT TIME ZONE 'Africa/Cairo');
                    IF p_visit_at >= v_earliest + interval '3 hours' THEN RETURN 'link_pending'; END IF;
                END IF;
                RETURN NULL;
            END;
            $$;
            SQL);
        DB::unprepared('REVOKE EXECUTE ON FUNCTION '.self::BLOCKER.' FROM PUBLIC;');
        foreach ($this->patches() as $signature => $patch) {
            FunctionDefinitionPatch::run($signature, $patch);
        }
        DB::unprepared('RESET ROLE; REVOKE CREATE ON SCHEMA public FROM clintra_jobs;');
    }

    public function down(): void
    {
        DB::unprepared('GRANT CREATE ON SCHEMA public TO clintra_jobs; SET ROLE clintra_jobs;');
        foreach (array_reverse($this->patches(), true) as $signature => $patch) {
            FunctionDefinitionPatch::run($signature, array_flip(array_reverse($patch, true)));
        }
        DB::unprepared('DROP FUNCTION '.self::BLOCKER.';');
        DB::unprepared('RESET ROLE; REVOKE CREATE ON SCHEMA public FROM clintra_jobs;');
        DB::unprepared('REVOKE SELECT (patient_id, marked_sent_at) ON messages FROM clintra_jobs;');
    }
};

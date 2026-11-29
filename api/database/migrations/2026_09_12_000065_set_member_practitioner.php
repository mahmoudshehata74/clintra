<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE UNIQUE INDEX memberships_one_active_doctor ON memberships (org_id, practitioner_id)
                WHERE is_active AND practitioner_id IS NOT NULL;
            GRANT SELECT (practitioner_id,rev) ON memberships TO clintra_staff;
            GRANT UPDATE (practitioner_id) ON memberships TO clintra_staff;
            GRANT INSERT (op_id,org_id,entity,entity_id,rev,actor_membership_id,device_id,applied_at,client_created_at)
                ON sync_ledger TO clintra_staff;
            SET ROLE clintra_staff;
            CREATE OR REPLACE FUNCTION set_member_practitioner(p jsonb) RETURNS jsonb
            LANGUAGE plpgsql SECURITY DEFINER SET search_path=public,pg_temp AS $$
            DECLARE
                v_actor uuid := current_membership(); v_org uuid := current_org();
                v_target uuid; v_practitioner uuid; v_before uuid; v_rev integer; v_now timestamptz := now();
                v_constraint text;
            BEGIN
                IF v_actor IS NULL OR v_org IS NULL OR NOT EXISTS(
                    SELECT 1 FROM memberships WHERE id=v_actor AND org_id=v_org AND role='owner' AND is_active
                ) THEN RETURN jsonb_build_object('ok',false,'reason','not_owner'); END IF;
                IF p IS NULL OR jsonb_typeof(p)<>'object' THEN
                    RETURN jsonb_build_object('ok',false,'reason','invalid_payload');
                END IF;
                IF NOT p ?& ARRAY['membership_id','practitioner_id','audit_id']
                    OR EXISTS(SELECT 1 FROM jsonb_object_keys(p) k WHERE k NOT IN ('membership_id','practitioner_id','audit_id'))
                    OR coalesce(p->>'membership_id' ~* '^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$',false)=false
                    OR coalesce(p->>'audit_id' ~* '^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$',false)=false
                    OR jsonb_typeof(p->'practitioner_id') NOT IN ('string','null')
                    OR (jsonb_typeof(p->'practitioner_id')='string' AND
                        coalesce(p->>'practitioner_id' ~* '^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$',false)=false)
                    THEN RETURN jsonb_build_object('ok',false,'reason','invalid_payload');
                END IF;
                v_target := (p->>'membership_id')::uuid;
                v_practitioner := (p->>'practitioner_id')::uuid;
                PERFORM pg_advisory_xact_lock(hashtextextended('sync_seq:'||v_org::text,0));
                IF v_practitioner IS NOT NULL THEN
                    PERFORM pg_advisory_xact_lock(hashtextextended('member_practitioner:'||v_org::text||':'||v_practitioner::text,0));
                END IF;
                SELECT practitioner_id INTO v_before FROM memberships
                    WHERE id=v_target AND org_id=v_org FOR UPDATE;
                IF NOT FOUND THEN RETURN jsonb_build_object('ok',false,'reason','not_found'); END IF;
                IF v_practitioner IS NOT NULL AND NOT EXISTS(
                    SELECT 1 FROM practitioners WHERE id=v_practitioner AND org_id=v_org
                ) THEN RETURN jsonb_build_object('ok',false,'reason','not_found'); END IF;
                IF v_before IS NOT DISTINCT FROM v_practitioner THEN
                    SELECT rev INTO v_rev FROM memberships WHERE id=v_target;
                    RETURN jsonb_build_object('ok',true,'changed',false,'rev',v_rev,'practitioner_id',v_before);
                END IF;
                IF v_practitioner IS NOT NULL AND EXISTS(
                    SELECT 1 FROM memberships WHERE org_id=v_org AND id<>v_target
                        AND practitioner_id=v_practitioner AND is_active
                ) THEN RETURN jsonb_build_object('ok',false,'reason','doctor_taken'); END IF;
                BEGIN
                    UPDATE memberships SET practitioner_id=v_practitioner WHERE id=v_target;
                    SELECT rev INTO v_rev FROM memberships WHERE id=v_target;
                    INSERT INTO audit_log(id,org_id,actor_membership_id,entity,entity_id,action,before,after,at)
                    VALUES((p->>'audit_id')::uuid,v_org,v_actor,'memberships',v_target,'update',
                        jsonb_build_object('practitioner_id',v_before),
                        jsonb_build_object('practitioner_id',v_practitioner),v_now);
                    INSERT INTO sync_ledger(op_id,org_id,entity,entity_id,rev,actor_membership_id,device_id,applied_at,client_created_at)
                    VALUES(gen_random_uuid(),v_org,'memberships',v_target,v_rev,v_actor,NULL,v_now,v_now);
                EXCEPTION WHEN unique_violation THEN
                    GET STACKED DIAGNOSTICS v_constraint = CONSTRAINT_NAME;
                    IF v_constraint = 'memberships_one_active_doctor' THEN
                        RETURN jsonb_build_object('ok',false,'reason','doctor_taken');
                    END IF;
                    RAISE;
                END;
                RETURN jsonb_build_object('ok',true,'changed',true,'rev',v_rev,'practitioner_id',v_practitioner);
            END;
            $$;
            REVOKE EXECUTE ON FUNCTION set_member_practitioner(jsonb) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION set_member_practitioner(jsonb) TO clintra_app;
            RESET ROLE;
        SQL);

        $this->setStaffDoctorGuard(true);
    }

    public function down(): void
    {
        $this->setStaffDoctorGuard(false);

        DB::unprepared(<<<'SQL'
            SET ROLE clintra_staff;
            DROP FUNCTION set_member_practitioner(jsonb);
            RESET ROLE;
            REVOKE INSERT (op_id,org_id,entity,entity_id,rev,actor_membership_id,device_id,applied_at,client_created_at)
                ON sync_ledger FROM clintra_staff;
            REVOKE UPDATE (practitioner_id) ON memberships FROM clintra_staff;
            REVOKE SELECT (practitioner_id,rev) ON memberships FROM clintra_staff;
            DROP INDEX IF EXISTS memberships_one_active_doctor;
        SQL);
    }

    private function setStaffDoctorGuard(bool $enable): void
    {
        // Keep the existing A1 add_staff_member body and its EXECUTE grants.
        // Patch only the pre-write check, and fail migration if that pinned body changed.
        $definition = DB::selectOne("SELECT pg_get_functiondef('add_staff_member(jsonb)'::regprocedure) AS body")->body;
        $anchor = '        -- 6. The user:';
        $guard = <<<'SQL'
        IF v_practitioner_id IS NOT NULL THEN
            PERFORM pg_advisory_xact_lock(hashtextextended(
                'member_practitioner:'||v_org_id::text||':'||v_practitioner_id::text,0));
            IF EXISTS(SELECT 1 FROM memberships WHERE org_id=v_org_id
                AND practitioner_id=v_practitioner_id AND is_active) THEN
                RAISE EXCEPTION 'add_staff_member: doctor_taken';
            END IF;
        END IF;

SQL;
        $from = $enable ? $anchor : $guard.$anchor;
        $to = $enable ? $guard.$anchor : $anchor;
        if (substr_count($definition, $from) !== 1 || ($enable && str_contains($definition, $guard))) {
            throw new \RuntimeException('Unexpected add_staff_member body during B7 migration');
        }

        DB::statement('SET ROLE clintra_staff');
        try {
            DB::unprepared(str_replace($from, $to, $definition));
        } finally {
            DB::statement('RESET ROLE');
        }
    }
};

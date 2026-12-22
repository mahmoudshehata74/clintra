<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The panel's clinic actions name the clinic their page is for: revoking a
 * device, approving a device or recovery code, and stopping or starting a
 * doctor take the clinic id and treat a target of any other clinic as
 * unknown (not_found, logged like any unknown target). Before, each acted
 * on whichever clinic's row the id named, so a crafted request could revoke
 * another clinic's device or mint a code for another clinic while the page
 * named this one.
 *
 * Each function is re-created with the new argument, keeping its owner and
 * giving EXECUTE to the same roles; the old signature is dropped. down()
 * restores the old definitions exactly.
 */
return new class extends Migration
{
    private const ADMIN_REVOKE_DEVICE_BEFORE = <<<'SQL'
        CREATE OR REPLACE FUNCTION platform.admin_revoke_device(p_session uuid, p_otp text, p_device_id uuid, p_log_id uuid)
         RETURNS jsonb
         LANGUAGE plpgsql
         SECURITY DEFINER
         SET search_path TO 'public', 'platform', 'pg_temp'
        AS $function$
            DECLARE
                v_state jsonb := platform.admin_session_actor(p_session,p_otp,true);
                v_admin uuid := (v_state->>'admin_user_id')::uuid;
                v_reason text := v_state->>'reason';
                v_org uuid; v_revoked timestamptz; v_owner uuid; v_now timestamptz;
                v_ip inet; v_agent text; v_clinic_audit boolean := false;
            BEGIN
                SELECT ip,user_agent INTO v_ip,v_agent FROM platform.admin_sessions WHERE id=p_session;
                IF v_reason IS NULL AND p_device_id IS NOT NULL THEN
                    SELECT org_id INTO v_org FROM device WHERE id=p_device_id;
                END IF;
                IF v_reason IS NULL THEN
                    IF p_device_id IS NULL THEN v_reason:='invalid_payload';
                    ELSIF v_org IS NULL THEN v_reason:='not_found';
                    ELSE
                        PERFORM pg_advisory_xact_lock(hashtextextended('sync_seq:'||v_org::text,0));
                        SELECT revoked_at INTO v_revoked FROM device WHERE id=p_device_id FOR UPDATE;
                        IF v_revoked IS NOT NULL THEN v_reason:='unchanged';
                        ELSE
                            SELECT id INTO v_owner FROM memberships
                            WHERE org_id=v_org AND role='owner' AND is_active ORDER BY id LIMIT 1;
                            v_now:=now();
                            UPDATE device SET revoked_at=v_now WHERE id=p_device_id;
                            DELETE FROM personal_access_tokens
                            WHERE tokenable_type='App\Models\Device' AND tokenable_id=p_device_id;
                            IF v_owner IS NOT NULL THEN
                                INSERT INTO audit_log(id,org_id,actor_membership_id,entity,entity_id,action,before,after,at)
                                VALUES (gen_random_uuid(),v_org,v_owner,'device',p_device_id,'update',
                                    jsonb_build_object('revoked_at',NULL),jsonb_build_object('revoked_at',v_now),v_now);
                                v_clinic_audit:=true;
                            END IF;
                        END IF;
                    END IF;
                END IF;
                PERFORM platform.admin_log_write(coalesce(p_log_id,gen_random_uuid()),v_admin,'device.revoke',v_org,p_device_id,
                    v_reason IS NULL,v_reason,v_state||jsonb_build_object('clinic_audit',v_clinic_audit),v_ip,v_agent);
                IF v_reason IS NOT NULL THEN RETURN jsonb_build_object('ok',false,'reason',v_reason)
                    || CASE WHEN coalesce((v_state->>'all_sessions_ended')::boolean,false)
                        THEN jsonb_build_object('all_sessions_ended',true) ELSE '{}'::jsonb END; END IF;
                RETURN jsonb_build_object('ok',true);
            END;
            $function$;
        SQL;

    private const ADMIN_REVOKE_DEVICE_AFTER = <<<'SQL'
        CREATE FUNCTION platform.admin_revoke_device(p_session uuid, p_otp text, p_org uuid, p_device_id uuid, p_log_id uuid)
         RETURNS jsonb
         LANGUAGE plpgsql
         SECURITY DEFINER
         SET search_path TO 'public', 'platform', 'pg_temp'
        AS $function$
            DECLARE
                v_state jsonb := platform.admin_session_actor(p_session,p_otp,true);
                v_admin uuid := (v_state->>'admin_user_id')::uuid;
                v_reason text := v_state->>'reason';
                v_org uuid; v_revoked timestamptz; v_owner uuid; v_now timestamptz;
                v_ip inet; v_agent text; v_clinic_audit boolean := false;
            BEGIN
                SELECT ip,user_agent INTO v_ip,v_agent FROM platform.admin_sessions WHERE id=p_session;
                IF v_reason IS NULL AND p_device_id IS NOT NULL THEN
                    -- Only a device of the clinic the panel page names; any other is unknown here.
                    SELECT org_id INTO v_org FROM device WHERE id=p_device_id AND org_id=p_org;
                END IF;
                IF v_reason IS NULL THEN
                    IF p_device_id IS NULL OR p_org IS NULL THEN v_reason:='invalid_payload';
                    ELSIF v_org IS NULL THEN v_reason:='not_found';
                    ELSE
                        PERFORM pg_advisory_xact_lock(hashtextextended('sync_seq:'||v_org::text,0));
                        SELECT revoked_at INTO v_revoked FROM device WHERE id=p_device_id FOR UPDATE;
                        IF v_revoked IS NOT NULL THEN v_reason:='unchanged';
                        ELSE
                            SELECT id INTO v_owner FROM memberships
                            WHERE org_id=v_org AND role='owner' AND is_active ORDER BY id LIMIT 1;
                            v_now:=now();
                            UPDATE device SET revoked_at=v_now WHERE id=p_device_id;
                            DELETE FROM personal_access_tokens
                            WHERE tokenable_type='App\Models\Device' AND tokenable_id=p_device_id;
                            IF v_owner IS NOT NULL THEN
                                INSERT INTO audit_log(id,org_id,actor_membership_id,entity,entity_id,action,before,after,at)
                                VALUES (gen_random_uuid(),v_org,v_owner,'device',p_device_id,'update',
                                    jsonb_build_object('revoked_at',NULL),jsonb_build_object('revoked_at',v_now),v_now);
                                v_clinic_audit:=true;
                            END IF;
                        END IF;
                    END IF;
                END IF;
                PERFORM platform.admin_log_write(coalesce(p_log_id,gen_random_uuid()),v_admin,'device.revoke',v_org,p_device_id,
                    v_reason IS NULL,v_reason,v_state||jsonb_build_object('clinic_audit',v_clinic_audit),v_ip,v_agent);
                IF v_reason IS NOT NULL THEN RETURN jsonb_build_object('ok',false,'reason',v_reason)
                    || CASE WHEN coalesce((v_state->>'all_sessions_ended')::boolean,false)
                        THEN jsonb_build_object('all_sessions_ended',true) ELSE '{}'::jsonb END; END IF;
                RETURN jsonb_build_object('ok',true);
            END;
            $function$;
        SQL;

    private const ADMIN_APPROVE_CODE_BEFORE = <<<'SQL'
        CREATE OR REPLACE FUNCTION platform.admin_approve_code(p_session uuid, p_otp text, p_approval_id uuid, p_code_hash text, p_log_id uuid)
         RETURNS jsonb
         LANGUAGE plpgsql
         SECURITY DEFINER
         SET search_path TO 'public', 'platform', 'pg_temp'
        AS $function$
            DECLARE
                v_state jsonb := platform.admin_session_actor(p_session,p_otp,true);
                v_admin uuid := (v_state->>'admin_user_id')::uuid;
                v_reason text := v_state->>'reason';
                v_approval platform.admin_approvals%ROWTYPE;
                v_org uuid; v_ip inet; v_agent text;
            BEGIN
                SELECT ip,user_agent INTO v_ip,v_agent FROM platform.admin_sessions WHERE id=p_session;
                IF v_reason IS NULL THEN
                    IF p_approval_id IS NULL OR coalesce(p_code_hash ~ '^[0-9a-f]{64}$',false)=false THEN v_reason:='invalid_payload';
                    ELSE
                        SELECT org_id INTO v_org FROM platform.admin_approvals WHERE id=p_approval_id;
                        IF FOUND THEN
                            PERFORM pg_advisory_xact_lock(hashtextextended('admin_code_mint',0));
                            PERFORM pg_advisory_xact_lock(hashtextextended('sync_seq:'||v_org::text,0));
                            SELECT * INTO v_approval FROM platform.admin_approvals WHERE id=p_approval_id FOR UPDATE;
                        ELSE v_reason:='not_found'; END IF;
                    END IF;
                END IF;
                IF v_reason IS NULL THEN
                    IF NOT FOUND THEN v_reason:='not_found';
                    ELSIF v_approval.approved_at IS NOT NULL THEN v_reason:='unchanged';
                    ELSIF v_approval.expires_at<=now() THEN v_reason:='expired';
                    ELSIF v_approval.requested_by=v_admin THEN v_reason:='same_admin';
                    ELSIF platform.admin_active_count()<2 THEN v_reason:='approval_unavailable';
                    ELSIF EXISTS(SELECT 1 FROM organizations WHERE id=v_org AND disabled_at IS NOT NULL) THEN v_reason:='org_disabled';
                    ELSIF NOT EXISTS(SELECT 1 FROM locations WHERE id=v_approval.location_id AND org_id=v_org) THEN v_reason:='location_mismatch';
                    ELSIF NOT EXISTS(SELECT 1 FROM memberships WHERE org_id=v_org AND role='owner' AND is_active) THEN v_reason:='no_owner';
                    ELSE
                            PERFORM mint_activation_code(jsonb_build_object('id',gen_random_uuid(),'org_id',v_org,
                                'location_id',v_approval.location_id,'code_hash',p_code_hash,'expires_at',
                                now()+CASE WHEN v_approval.purpose='owner_recovery' THEN interval '24 hours' ELSE interval '72 hours' END,
                                'audit_id',gen_random_uuid(),'purpose',v_approval.purpose));
                            UPDATE platform.admin_approvals SET approved_by=v_admin,approved_at=now() WHERE id=p_approval_id;
                            INSERT INTO admin_code_notices(id,org_id,purpose,issued_at)
                            VALUES(gen_random_uuid(),v_org,v_approval.purpose,now());
                    END IF;
                END IF;
                PERFORM platform.admin_log_write(coalesce(p_log_id,gen_random_uuid()),v_admin,'code.mint_approve',v_org,
                    p_approval_id,v_reason IS NULL,v_reason,v_state,v_ip,v_agent);
                IF v_reason IS NOT NULL THEN RETURN jsonb_build_object('ok',false,'reason',v_reason)
                    || CASE WHEN coalesce((v_state->>'all_sessions_ended')::boolean,false)
                        THEN jsonb_build_object('all_sessions_ended',true) ELSE '{}'::jsonb END; END IF;
                RETURN jsonb_build_object('ok',true);
            END;
            $function$;
        SQL;

    private const ADMIN_APPROVE_CODE_AFTER = <<<'SQL'
        CREATE FUNCTION platform.admin_approve_code(p_session uuid, p_otp text, p_org uuid, p_approval_id uuid, p_code_hash text, p_log_id uuid)
         RETURNS jsonb
         LANGUAGE plpgsql
         SECURITY DEFINER
         SET search_path TO 'public', 'platform', 'pg_temp'
        AS $function$
            DECLARE
                v_state jsonb := platform.admin_session_actor(p_session,p_otp,true);
                v_admin uuid := (v_state->>'admin_user_id')::uuid;
                v_reason text := v_state->>'reason';
                v_approval platform.admin_approvals%ROWTYPE;
                v_org uuid; v_ip inet; v_agent text;
            BEGIN
                SELECT ip,user_agent INTO v_ip,v_agent FROM platform.admin_sessions WHERE id=p_session;
                IF v_reason IS NULL THEN
                    IF p_org IS NULL OR p_approval_id IS NULL OR coalesce(p_code_hash ~ '^[0-9a-f]{64}$',false)=false THEN v_reason:='invalid_payload';
                    ELSE
                        -- Only an approval of the clinic the panel page names; any other is unknown here.
                        SELECT org_id INTO v_org FROM platform.admin_approvals WHERE id=p_approval_id AND org_id=p_org;
                        IF FOUND THEN
                            PERFORM pg_advisory_xact_lock(hashtextextended('admin_code_mint',0));
                            PERFORM pg_advisory_xact_lock(hashtextextended('sync_seq:'||v_org::text,0));
                            SELECT * INTO v_approval FROM platform.admin_approvals WHERE id=p_approval_id FOR UPDATE;
                        ELSE v_reason:='not_found'; END IF;
                    END IF;
                END IF;
                IF v_reason IS NULL THEN
                    IF NOT FOUND THEN v_reason:='not_found';
                    ELSIF v_approval.approved_at IS NOT NULL THEN v_reason:='unchanged';
                    ELSIF v_approval.expires_at<=now() THEN v_reason:='expired';
                    ELSIF v_approval.requested_by=v_admin THEN v_reason:='same_admin';
                    ELSIF platform.admin_active_count()<2 THEN v_reason:='approval_unavailable';
                    ELSIF EXISTS(SELECT 1 FROM organizations WHERE id=v_org AND disabled_at IS NOT NULL) THEN v_reason:='org_disabled';
                    ELSIF NOT EXISTS(SELECT 1 FROM locations WHERE id=v_approval.location_id AND org_id=v_org) THEN v_reason:='location_mismatch';
                    ELSIF NOT EXISTS(SELECT 1 FROM memberships WHERE org_id=v_org AND role='owner' AND is_active) THEN v_reason:='no_owner';
                    ELSE
                            PERFORM mint_activation_code(jsonb_build_object('id',gen_random_uuid(),'org_id',v_org,
                                'location_id',v_approval.location_id,'code_hash',p_code_hash,'expires_at',
                                now()+CASE WHEN v_approval.purpose='owner_recovery' THEN interval '24 hours' ELSE interval '72 hours' END,
                                'audit_id',gen_random_uuid(),'purpose',v_approval.purpose));
                            UPDATE platform.admin_approvals SET approved_by=v_admin,approved_at=now() WHERE id=p_approval_id;
                            INSERT INTO admin_code_notices(id,org_id,purpose,issued_at)
                            VALUES(gen_random_uuid(),v_org,v_approval.purpose,now());
                    END IF;
                END IF;
                PERFORM platform.admin_log_write(coalesce(p_log_id,gen_random_uuid()),v_admin,'code.mint_approve',v_org,
                    p_approval_id,v_reason IS NULL,v_reason,v_state,v_ip,v_agent);
                IF v_reason IS NOT NULL THEN RETURN jsonb_build_object('ok',false,'reason',v_reason)
                    || CASE WHEN coalesce((v_state->>'all_sessions_ended')::boolean,false)
                        THEN jsonb_build_object('all_sessions_ended',true) ELSE '{}'::jsonb END; END IF;
                RETURN jsonb_build_object('ok',true);
            END;
            $function$;
        SQL;

    private const ADMIN_SET_PRACTITIONER_ACTIVE_BEFORE = <<<'SQL'
        CREATE OR REPLACE FUNCTION platform.admin_set_practitioner_active(p_session uuid, p_otp text, p_practitioner uuid, p_active boolean, p_log_id uuid)
         RETURNS jsonb
         LANGUAGE plpgsql
         SECURITY DEFINER
         SET search_path TO 'public', 'platform', 'pg_temp'
        AS $function$
            DECLARE
                v_state jsonb := platform.admin_session_actor(p_session,p_otp,true);
                v_admin uuid := (v_state->>'admin_user_id')::uuid;
                v_reason text := v_state->>'reason';
                v_ip inet; v_agent text; v_result jsonb; v_org uuid; v_count bigint;
                v_action text := CASE WHEN p_active THEN 'practitioner.activate'
                    ELSE 'practitioner.deactivate' END;
            BEGIN
                SELECT ip,user_agent INTO v_ip,v_agent FROM platform.admin_sessions WHERE id=p_session;
                IF v_reason IS NULL THEN
                    IF p_practitioner IS NULL OR p_active IS NULL THEN v_reason := 'invalid_payload';
                    ELSE
                        v_result := set_practitioner_active(jsonb_build_object(
                            'practitioner_id',p_practitioner,'active',p_active,'audit_id',gen_random_uuid()));
                        IF v_result ? 'org_id' THEN v_org := (v_result->>'org_id')::uuid; END IF;
                        IF NOT (v_result->>'ok')::boolean THEN
                            v_reason := v_result->>'reason';
                            IF v_result ? 'count' THEN v_count := (v_result->>'count')::bigint; END IF;
                        END IF;
                    END IF;
                END IF;
                PERFORM platform.admin_log_write(coalesce(p_log_id,gen_random_uuid()),v_admin,v_action,
                    v_org,p_practitioner,v_reason IS NULL,v_reason,
                    jsonb_build_object('active',p_active,'count',v_count),v_ip,v_agent);
                IF v_reason IS NOT NULL THEN
                    RETURN jsonb_build_object('ok',false,'reason',v_reason)
                        || CASE WHEN v_count IS NOT NULL THEN jsonb_build_object('count',v_count)
                            ELSE '{}'::jsonb END
                        || CASE WHEN coalesce((v_state->>'all_sessions_ended')::boolean,false)
                            THEN jsonb_build_object('all_sessions_ended',true) ELSE '{}'::jsonb END;
                END IF;
                RETURN jsonb_build_object('ok',true,'id',p_practitioner,'active',p_active);
            END;
            $function$;
        SQL;

    private const ADMIN_SET_PRACTITIONER_ACTIVE_AFTER = <<<'SQL'
        CREATE FUNCTION platform.admin_set_practitioner_active(p_session uuid, p_otp text, p_org uuid, p_practitioner uuid, p_active boolean, p_log_id uuid)
         RETURNS jsonb
         LANGUAGE plpgsql
         SECURITY DEFINER
         SET search_path TO 'public', 'platform', 'pg_temp'
        AS $function$
            DECLARE
                v_state jsonb := platform.admin_session_actor(p_session,p_otp,true);
                v_admin uuid := (v_state->>'admin_user_id')::uuid;
                v_reason text := v_state->>'reason';
                v_ip inet; v_agent text; v_result jsonb; v_org uuid; v_count bigint;
                v_action text := CASE WHEN p_active THEN 'practitioner.activate'
                    ELSE 'practitioner.deactivate' END;
            BEGIN
                SELECT ip,user_agent INTO v_ip,v_agent FROM platform.admin_sessions WHERE id=p_session;
                IF v_reason IS NULL THEN
                    IF p_org IS NULL OR p_practitioner IS NULL OR p_active IS NULL THEN v_reason := 'invalid_payload';
                    ELSE
                        -- Only a doctor of the clinic the panel page names. This role
                        -- cannot read practitioners, so the change runs in its own block
                        -- and is rolled back, as unknown, when the doctor is another
                        -- clinic's (its refusal reasons would describe that clinic too).
                        BEGIN
                            v_result := set_practitioner_active(jsonb_build_object(
                                'practitioner_id',p_practitioner,'active',p_active,'audit_id',gen_random_uuid()));
                            IF (v_result->>'org_id')::uuid IS DISTINCT FROM p_org THEN
                                RAISE EXCEPTION 'practitioner of another clinic' USING ERRCODE = 'P0404';
                            END IF;
                        EXCEPTION WHEN SQLSTATE 'P0404' THEN
                            v_result := jsonb_build_object('ok',false,'reason','not_found');
                        END;
                        IF v_result ? 'org_id' THEN v_org := (v_result->>'org_id')::uuid; END IF;
                        IF NOT (v_result->>'ok')::boolean THEN
                            v_reason := v_result->>'reason';
                            IF v_result ? 'count' THEN v_count := (v_result->>'count')::bigint; END IF;
                        END IF;
                    END IF;
                END IF;
                PERFORM platform.admin_log_write(coalesce(p_log_id,gen_random_uuid()),v_admin,v_action,
                    v_org,p_practitioner,v_reason IS NULL,v_reason,
                    jsonb_build_object('active',p_active,'count',v_count),v_ip,v_agent);
                IF v_reason IS NOT NULL THEN
                    RETURN jsonb_build_object('ok',false,'reason',v_reason)
                        || CASE WHEN v_count IS NOT NULL THEN jsonb_build_object('count',v_count)
                            ELSE '{}'::jsonb END
                        || CASE WHEN coalesce((v_state->>'all_sessions_ended')::boolean,false)
                            THEN jsonb_build_object('all_sessions_ended',true) ELSE '{}'::jsonb END;
                END IF;
                RETURN jsonb_build_object('ok',true,'id',p_practitioner,'active',p_active);
            END;
            $function$;
        SQL;

    public function up(): void
    {
        $this->replace('platform.admin_revoke_device(uuid,text,uuid,uuid)', 'platform.admin_revoke_device(uuid,text,uuid,uuid,uuid)', 'clintra_admin_device', self::ADMIN_REVOKE_DEVICE_AFTER);
        $this->replace('platform.admin_approve_code(uuid,text,uuid,text,uuid)', 'platform.admin_approve_code(uuid,text,uuid,uuid,text,uuid)', 'clintra_admin_mint', self::ADMIN_APPROVE_CODE_AFTER);
        $this->replace('platform.admin_set_practitioner_active(uuid,text,uuid,boolean,uuid)', 'platform.admin_set_practitioner_active(uuid,text,uuid,uuid,boolean,uuid)', 'clintra_admin_provision', self::ADMIN_SET_PRACTITIONER_ACTIVE_AFTER);
    }

    public function down(): void
    {
        $this->replace('platform.admin_set_practitioner_active(uuid,text,uuid,uuid,boolean,uuid)', 'platform.admin_set_practitioner_active(uuid,text,uuid,boolean,uuid)', 'clintra_admin_provision', self::ADMIN_SET_PRACTITIONER_ACTIVE_BEFORE);
        $this->replace('platform.admin_approve_code(uuid,text,uuid,uuid,text,uuid)', 'platform.admin_approve_code(uuid,text,uuid,text,uuid)', 'clintra_admin_mint', self::ADMIN_APPROVE_CODE_BEFORE);
        $this->replace('platform.admin_revoke_device(uuid,text,uuid,uuid,uuid)', 'platform.admin_revoke_device(uuid,text,uuid,uuid)', 'clintra_admin_device', self::ADMIN_REVOKE_DEVICE_BEFORE);
    }

    /** Drops $old and creates $definition, owned by $owner, callable by the panel role only (and its owner). */
    private function replace(string $old, string $new, string $owner, string $definition): void
    {
        DB::unprepared("DROP FUNCTION IF EXISTS {$new}");
        DB::unprepared($definition);
        // The owner needs CREATE on the schema to receive the function; only for this step.
        DB::unprepared("GRANT CREATE ON SCHEMA platform TO {$owner}");
        DB::unprepared("ALTER FUNCTION {$new} OWNER TO {$owner}");
        DB::unprepared("REVOKE CREATE ON SCHEMA platform FROM {$owner}");
        DB::unprepared("REVOKE ALL ON FUNCTION {$new} FROM PUBLIC");
        DB::unprepared("GRANT EXECUTE ON FUNCTION {$new} TO clintra_admin_app");
        DB::unprepared("DROP FUNCTION {$old}");
    }
};

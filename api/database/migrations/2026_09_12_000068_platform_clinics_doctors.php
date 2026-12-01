<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** The panel's two B8 writes stay behind the existing narrow action roles. */
return new class extends Migration
{
    public function up(): void
    {
        // Only the columns the doctor helper reads or writes. The visits read
        // supplies a count of upcoming bookings, never patient details.
        DB::unprepared(<<<'SQL'
            GRANT SELECT (is_active,rev) ON practitioners TO clintra_provision;
            GRANT UPDATE (is_active) ON practitioners TO clintra_provision;
            GRANT SELECT (practitioner_id,visit_date,status) ON visits TO clintra_provision;
            GRANT EXECUTE ON FUNCTION provision_organization(jsonb) TO clintra_admin_provision;
        SQL);

        DB::unprepared(<<<'SQL'
            SET ROLE clintra_provision;
            CREATE OR REPLACE FUNCTION set_practitioner_active(p jsonb) RETURNS jsonb
            LANGUAGE plpgsql SECURITY DEFINER SET search_path=public,pg_temp AS $$
            DECLARE
                v_id uuid; v_org uuid; v_owner uuid; v_before boolean;
                v_active boolean; v_rev integer; v_count bigint;
                v_now timestamptz := now();
            BEGIN
                IF p IS NULL OR jsonb_typeof(p)<>'object'
                    OR NOT p ?& ARRAY['practitioner_id','active','audit_id']
                    OR EXISTS(SELECT 1 FROM jsonb_object_keys(p) k
                        WHERE k NOT IN ('practitioner_id','active','audit_id'))
                    OR jsonb_typeof(p->'practitioner_id')<>'string'
                    OR coalesce(p->>'practitioner_id' ~* '^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$',false)=false
                    OR jsonb_typeof(p->'active')<>'boolean'
                    OR jsonb_typeof(p->'audit_id')<>'string'
                    OR coalesce(p->>'audit_id' ~* '^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$',false)=false
                THEN RETURN jsonb_build_object('ok',false,'reason','invalid_payload'); END IF;
                v_id := (p->>'practitioner_id')::uuid;
                v_active := (p->>'active')::boolean;
                SELECT org_id INTO v_org FROM practitioners WHERE id=v_id;
                IF v_org IS NULL THEN RETURN jsonb_build_object('ok',false,'reason','not_found'); END IF;

                -- Serializes platform writes with clinic sync and other panel
                -- changes, then locks the target row before testing its state.
                PERFORM pg_advisory_xact_lock(hashtextextended('sync_seq:'||v_org::text,0));
                SELECT is_active INTO v_before FROM practitioners WHERE id=v_id AND org_id=v_org FOR UPDATE;
                IF NOT FOUND THEN RETURN jsonb_build_object('ok',false,'reason','not_found'); END IF;
                IF EXISTS(SELECT 1 FROM organizations WHERE id=v_org AND disabled_at IS NOT NULL) THEN
                    RETURN jsonb_build_object('ok',false,'reason','org_disabled','org_id',v_org);
                END IF;
                IF v_before IS NOT DISTINCT FROM v_active THEN
                    RETURN jsonb_build_object('ok',false,'reason','unchanged','org_id',v_org);
                END IF;
                IF NOT v_active THEN
                    IF NOT EXISTS(SELECT 1 FROM practitioners
                        WHERE org_id=v_org AND id<>v_id AND is_active) THEN
                        RETURN jsonb_build_object('ok',false,'reason','last_doctor','org_id',v_org);
                    END IF;
                    SELECT count(*) INTO v_count FROM visits
                    WHERE practitioner_id=v_id
                      AND visit_date >= (now() AT TIME ZONE 'Africa/Cairo')::date
                      AND status IN ('booked','confirmed','arrived','in_room');
                    IF v_count>0 THEN
                        RETURN jsonb_build_object('ok',false,'reason','has_upcoming_visits',
                            'org_id',v_org,'count',v_count);
                    END IF;
                END IF;
                SELECT id INTO v_owner FROM memberships
                    WHERE org_id=v_org AND role='owner' AND is_active ORDER BY id LIMIT 1;
                IF v_owner IS NULL THEN
                    RETURN jsonb_build_object('ok',false,'reason','no_owner','org_id',v_org);
                END IF;

                UPDATE practitioners SET is_active=v_active WHERE id=v_id;
                SELECT rev INTO v_rev FROM practitioners WHERE id=v_id;
                INSERT INTO audit_log(id,org_id,actor_membership_id,entity,entity_id,action,before,after,at)
                VALUES((p->>'audit_id')::uuid,v_org,v_owner,'practitioners',v_id,'update',
                    jsonb_build_object('is_active',v_before),jsonb_build_object('is_active',v_active),v_now);
                INSERT INTO sync_ledger(op_id,org_id,entity,entity_id,rev,actor_membership_id,device_id,applied_at,client_created_at)
                VALUES(gen_random_uuid(),v_org,'practitioners',v_id,v_rev,v_owner,NULL,v_now,v_now);
                RETURN jsonb_build_object('ok',true,'org_id',v_org,'id',v_id,'active',v_active,'rev',v_rev);
            END;
            $$;
            REVOKE EXECUTE ON FUNCTION set_practitioner_active(jsonb) FROM PUBLIC;
            RESET ROLE;
            GRANT EXECUTE ON FUNCTION set_practitioner_active(jsonb) TO clintra_admin_provision;
        SQL);

        $this->patchReadFunctions(true);
        $this->patchAdminLogActions(true);
        $this->createPlatformFunctions();
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            REVOKE EXECUTE ON FUNCTION platform.admin_provision_organization(uuid,text,jsonb,uuid) FROM clintra_admin_app;
            REVOKE EXECUTE ON FUNCTION platform.admin_set_practitioner_active(uuid,text,uuid,boolean,uuid) FROM clintra_admin_app;
            SET ROLE clintra_admin_provision;
            DROP FUNCTION platform.admin_provision_organization(uuid,text,jsonb,uuid);
            DROP FUNCTION platform.admin_set_practitioner_active(uuid,text,uuid,boolean,uuid);
            RESET ROLE;
        SQL);
        $this->patchAdminLogActions(false);
        $this->patchReadFunctions(false);
        DB::unprepared(<<<'SQL'
            REVOKE EXECUTE ON FUNCTION set_practitioner_active(jsonb) FROM clintra_admin_provision;
            SET ROLE clintra_provision;
            DROP FUNCTION set_practitioner_active(jsonb);
            RESET ROLE;
            REVOKE EXECUTE ON FUNCTION provision_organization(jsonb) FROM clintra_admin_provision;
            REVOKE SELECT (practitioner_id,visit_date,status) ON visits FROM clintra_provision;
            REVOKE UPDATE (is_active) ON practitioners FROM clintra_provision;
            REVOKE SELECT (is_active,rev) ON practitioners FROM clintra_provision;
        SQL);
    }

    private function createPlatformFunctions(): void
    {
        DB::unprepared(<<<'SQL'
            GRANT CREATE ON SCHEMA platform TO clintra_admin_provision;
            SET ROLE clintra_admin_provision;
            CREATE OR REPLACE FUNCTION platform.admin_provision_organization(p_session uuid,p_otp text,p_payload jsonb,p_log_id uuid)
            RETURNS jsonb LANGUAGE plpgsql SECURITY DEFINER SET search_path=public,platform,pg_temp AS $$
            DECLARE
                v_state jsonb := platform.admin_session_actor(p_session,p_otp,true);
                v_admin uuid := (v_state->>'admin_user_id')::uuid;
                v_reason text := v_state->>'reason';
                v_ip inet; v_agent text; v_org uuid; v_location uuid; v_user uuid;
                v_practitioner uuid; v_name text; v_payload jsonb;
                v_result jsonb;
            BEGIN
                SELECT ip,user_agent INTO v_ip,v_agent FROM platform.admin_sessions WHERE id=p_session;
                IF v_reason IS NULL THEN
                    IF p_payload IS NULL OR jsonb_typeof(p_payload)<>'object'
                        OR NOT p_payload ?& ARRAY['org_name','org_specialty','location_name',
                            'location_address','location_phone','practitioner_full_name','practitioner_title',
                            'practitioner_syndicate_number','owner_name','owner_phone','activation_code_hash']
                        OR EXISTS(SELECT 1 FROM jsonb_object_keys(p_payload) k WHERE k NOT IN
                            ('org_name','org_specialty','location_name','location_address','location_phone',
                             'practitioner_full_name','practitioner_title','practitioner_syndicate_number',
                             'owner_name','owner_phone','activation_code_hash'))
                        OR jsonb_typeof(p_payload->'org_name')<>'string'
                        OR jsonb_typeof(p_payload->'org_specialty')<>'string'
                        OR jsonb_typeof(p_payload->'location_name')<>'string'
                        OR jsonb_typeof(p_payload->'location_address')<>'string'
                        OR jsonb_typeof(p_payload->'location_phone')<>'string'
                        OR jsonb_typeof(p_payload->'practitioner_full_name')<>'string'
                        OR jsonb_typeof(p_payload->'practitioner_title')<>'string'
                        OR jsonb_typeof(p_payload->'practitioner_syndicate_number') NOT IN ('string','null')
                        OR jsonb_typeof(p_payload->'owner_name')<>'string'
                        OR jsonb_typeof(p_payload->'owner_phone')<>'string'
                        OR jsonb_typeof(p_payload->'activation_code_hash')<>'string'
                    THEN v_reason := 'invalid_payload';
                    ELSE
                        v_name := p_payload->>'org_name';
                        IF char_length(btrim(v_name)) NOT BETWEEN 1 AND 255
                            OR p_payload->>'org_specialty' NOT IN
                                ('general','dental','physiotherapy','dermatology','pediatrics','obgyn',
                                 'ophthalmology','ent','orthopedics','internal','cardiology','other')
                            OR char_length(btrim(p_payload->>'location_name')) NOT BETWEEN 1 AND 255
                            OR char_length(btrim(p_payload->>'location_address')) NOT BETWEEN 1 AND 255
                            OR p_payload->>'location_phone' !~ '^\+[1-9][0-9]{1,14}$'
                            OR char_length(btrim(p_payload->>'practitioner_full_name')) NOT BETWEEN 1 AND 255
                            OR char_length(btrim(p_payload->>'practitioner_title')) NOT BETWEEN 1 AND 255
                            OR char_length(coalesce(p_payload->>'practitioner_syndicate_number',''))>50
                            OR char_length(btrim(p_payload->>'owner_name')) NOT BETWEEN 1 AND 255
                            OR p_payload->>'owner_phone' !~ '^\+[1-9][0-9]{1,14}$'
                            OR p_payload->>'activation_code_hash' !~ '^[0-9a-f]{64}$'
                        THEN v_reason := 'invalid_payload'; END IF;
                    END IF;
                END IF;
                IF v_reason IS NULL THEN
                    v_org := gen_random_uuid(); v_location := gen_random_uuid();
                    v_user := gen_random_uuid(); v_practitioner := gen_random_uuid();
                    v_payload := jsonb_build_object(
                        'org_id',v_org,'org_name',v_name,'plan_tier','small',
                        'org_specialty',p_payload->>'org_specialty',
                        'location_id',v_location,'location_org_id',v_org,
                        'location_name',p_payload->>'location_name',
                        'location_address',p_payload->>'location_address',
                        'location_phone',p_payload->>'location_phone',
                        'user_id',v_user,'user_full_name',p_payload->>'owner_name',
                        'user_phone',p_payload->>'owner_phone',
                        'practitioner_id',v_practitioner,'practitioner_org_id',v_org,
                        'practitioner_full_name',p_payload->>'practitioner_full_name',
                        'practitioner_title',p_payload->>'practitioner_title',
                        'practitioner_syndicate_number',p_payload->>'practitioner_syndicate_number',
                        'specialty_id',NULL,'practitioner_location_id',gen_random_uuid(),
                        'membership_id',gen_random_uuid(),'membership_org_id',v_org,
                        'role','owner','location_scope','all','practitioner_scope','all',
                        'pin_hash',NULL,'pin_salt',NULL,
                        'activation_code_id',gen_random_uuid(),
                        'activation_code_hash',p_payload->>'activation_code_hash',
                        'activation_code_expires_at',now()+interval '72 hours',
                        'audit_organization_id',gen_random_uuid(),
                        'audit_location_id',gen_random_uuid(),'audit_user_id',gen_random_uuid(),
                        'audit_practitioner_id',gen_random_uuid(),
                        'audit_practitioner_location_id',gen_random_uuid(),
                        'audit_membership_id',gen_random_uuid(),
                        'audit_activation_code_id',gen_random_uuid());
                    BEGIN
                        v_result := provision_organization(v_payload);
                        v_reason := v_result->>'reason';
                    EXCEPTION WHEN SQLSTATE 'CL409' THEN
                        v_reason := 'unchanged';
                    END;
                    IF v_reason IS NOT NULL THEN v_org := NULL; END IF;
                END IF;
                PERFORM platform.admin_log_write(coalesce(p_log_id,gen_random_uuid()),v_admin,'org.provision',
                    v_org,v_org,v_reason IS NULL,v_reason,
                    jsonb_build_object('clinic_name',v_name),v_ip,v_agent);
                IF v_reason IS NOT NULL THEN
                    RETURN jsonb_build_object('ok',false,'reason',v_reason) ||
                        CASE WHEN coalesce((v_state->>'all_sessions_ended')::boolean,false)
                            THEN jsonb_build_object('all_sessions_ended',true) ELSE '{}'::jsonb END;
                END IF;
                RETURN jsonb_build_object('ok',true,'id',v_org);
            END;
            $$;
            REVOKE EXECUTE ON FUNCTION platform.admin_provision_organization(uuid,text,jsonb,uuid) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION platform.admin_provision_organization(uuid,text,jsonb,uuid) TO clintra_admin_app;

            CREATE OR REPLACE FUNCTION platform.admin_set_practitioner_active(
                p_session uuid,p_otp text,p_practitioner uuid,p_active boolean,p_log_id uuid)
            RETURNS jsonb LANGUAGE plpgsql SECURITY DEFINER SET search_path=public,platform,pg_temp AS $$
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
            $$;
            REVOKE EXECUTE ON FUNCTION platform.admin_set_practitioner_active(uuid,text,uuid,boolean,uuid) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION platform.admin_set_practitioner_active(uuid,text,uuid,boolean,uuid) TO clintra_admin_app;
            RESET ROLE;
            REVOKE CREATE ON SCHEMA platform FROM clintra_admin_provision;
        SQL);
    }

    private function patchReadFunctions(bool $enable): void
    {
        if ($enable) {
            DB::statement('GRANT SELECT (specialty) ON organizations TO clintra_admin_stats');
        }
        $this->patchOrgDetail($enable);

        $body = DB::selectOne("SELECT pg_get_functiondef('platform.admin_org_figures(uuid,date,date,uuid)'::regprocedure) AS body")->body;
        if ($enable) {
            $body = $this->replaceOnce('/RETURNS TABLE\s*\((.*?)\)\s*LANGUAGE/s',
                'RETURNS TABLE($1, specialty text) LANGUAGE', $body, 'figures return type');
            $body = $this->replaceOnce('/(BETWEEN\s+v_from\s+AND\s+v_to\s*\))(\s+FROM\s+organizations\s+o\s+ORDER\s+BY\s+o\.name\s*,\s*o\.id\s*;)/i',
                '$1, o.specialty$2', $body, 'figures specialty value');
        } else {
            $body = $this->replaceOnce('/,\s*specialty\s+text\s*\)\s*LANGUAGE/i',
                ') LANGUAGE', $body, 'figures return type rollback');
            $body = $this->replaceOnce('/,\s*o\.specialty(\s+FROM\s+organizations\s+o\s+ORDER\s+BY\s+o\.name\s*,\s*o\.id\s*;)/i',
                '$1', $body, 'figures specialty rollback');
        }
        DB::statement('DROP FUNCTION platform.admin_org_figures(uuid,date,date,uuid)');
        DB::statement('GRANT CREATE ON SCHEMA platform TO clintra_admin_stats');
        DB::statement('SET ROLE clintra_admin_stats');
        DB::unprepared($body);
        DB::statement('RESET ROLE');
        DB::statement('REVOKE CREATE ON SCHEMA platform FROM clintra_admin_stats');
        DB::statement('REVOKE EXECUTE ON FUNCTION platform.admin_org_figures(uuid,date,date,uuid) FROM PUBLIC');
        DB::statement('GRANT EXECUTE ON FUNCTION platform.admin_org_figures(uuid,date,date,uuid) TO clintra_admin_app');
        if (! $enable) {
            DB::statement('REVOKE SELECT (specialty) ON organizations FROM clintra_admin_stats');
        }
    }

    private function patchOrgDetail(bool $enable): void
    {
        $body = DB::selectOne("SELECT pg_get_functiondef('platform.admin_org_detail(uuid,uuid)'::regprocedure) AS body")->body;
        $body = $enable
            ? $this->replaceOnce("/('name'\s*,\s*o\.name\s*,)(\s*'disabled_at')/", '$1\'specialty\',o.specialty,$2', $body, 'detail specialty')
            : $this->replaceOnce("/('name'\s*,\s*o\.name\s*,)\s*'specialty'\s*,\s*o\.specialty\s*,(\s*'disabled_at')/", '$1$2', $body, 'detail specialty rollback');
        DB::statement('GRANT CREATE ON SCHEMA platform TO clintra_admin_stats');
        DB::statement('SET ROLE clintra_admin_stats');
        DB::unprepared($body);
        DB::statement('RESET ROLE');
        DB::statement('REVOKE CREATE ON SCHEMA platform FROM clintra_admin_stats');
    }

    private function patchAdminLogActions(bool $enable): void
    {
        $before = "'practitioner.add'";
        $after = "'practitioner.add','practitioner.deactivate','practitioner.activate'";
        $body = DB::selectOne("SELECT pg_get_functiondef('platform.admin_log_write(uuid,uuid,text,uuid,uuid,boolean,text,jsonb,inet,text)'::regprocedure) AS body")->body;
        $count = 0;
        $body = str_replace($enable ? $before : $after, $enable ? $after : $before, $body, $count);
        if ($count !== 1) {
            throw new RuntimeException("admin_log_write action anchor changed ({$count})");
        }
        DB::statement('GRANT CREATE ON SCHEMA platform TO clintra_admin_auth');
        DB::statement('SET ROLE clintra_admin_auth');
        DB::unprepared($body);
        DB::statement('RESET ROLE');
        DB::statement('REVOKE CREATE ON SCHEMA platform FROM clintra_admin_auth');

        $actions = "'admin.login','admin.logout','admin.password_change','figures.view','org.provision',".
            "'code.mint_request','code.mint_approve','device.revoke','org.disable','org.enable',".
            "'support.open','cli.provision','cli.mint','cli.revoke','cli.admin_create',".
            "'cli.org_disable','cli.org_enable','admin.log_view','practitioner.add'".
            ($enable ? ",'practitioner.deactivate','practitioner.activate'" : '');
        DB::statement('ALTER TABLE platform.admin_log DROP CONSTRAINT admin_log_action_check');
        DB::statement('ALTER TABLE platform.admin_log ADD CONSTRAINT admin_log_action_check CHECK (action IN ('.$actions.'))'.
            ($enable ? '' : ' NOT VALID'));
    }

    private function replaceOnce(string $pattern, string $replacement, string $body, string $anchor): string
    {
        $changed = preg_replace($pattern, $replacement, $body, -1, $count);
        if ($changed === null || $count !== 1) {
            throw new RuntimeException("Function body changed at {$anchor} ({$count})");
        }
        return $changed;
    }
};

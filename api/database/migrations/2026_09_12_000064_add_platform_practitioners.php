<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            -- A platform write has no originating clinic device. Every device sees
            -- org ledger rows, including rows with a null source device.
            ALTER TABLE sync_ledger ALTER COLUMN device_id DROP NOT NULL;
            ALTER TABLE practitioner_locations ADD COLUMN IF NOT EXISTS rev integer NOT NULL DEFAULT 1;
            CREATE TRIGGER practitioner_locations_enforce_rev BEFORE INSERT OR UPDATE ON practitioner_locations
                FOR EACH ROW EXECUTE FUNCTION enforce_row_rev();

            GRANT SELECT (id,org_id,full_name,title,syndicate_number,is_active) ON practitioners TO clintra_admin_stats;
            GRANT SELECT (practitioner_id,location_id,is_active) ON practitioner_locations TO clintra_admin_stats;

            GRANT CREATE ON SCHEMA platform TO clintra_admin_stats;
            SET ROLE clintra_admin_stats;
            CREATE OR REPLACE FUNCTION platform.admin_org_detail(p_session uuid, p_org uuid) RETURNS jsonb
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, platform, pg_temp AS $$
            DECLARE
                v_state jsonb := platform.admin_session_actor(p_session,NULL,false);
                v_admin uuid := (v_state->>'admin_user_id')::uuid;
                v_reason text := v_state->>'reason';
                v_ip inet; v_agent text; v_org jsonb;
            BEGIN
                SELECT s.ip,s.user_agent INTO v_ip,v_agent FROM platform.admin_sessions s WHERE s.id=p_session;
                IF v_reason IS NULL THEN
                    IF p_org IS NULL THEN v_reason := 'invalid_payload';
                    ELSE
                        SELECT jsonb_build_object('id',o.id,'name',o.name,'disabled_at',o.disabled_at,
                            'disabled_reason',o.disabled_reason,'locations',coalesce((
                                SELECT jsonb_agg(jsonb_build_object('id',l.id,'name',l.name) ORDER BY l.name,l.id)
                                FROM locations l WHERE l.org_id=o.id),'[]'::jsonb),
                            'practitioners',coalesce((
                                SELECT jsonb_agg(jsonb_build_object('id',pr.id,'full_name',pr.full_name,
                                    'title',pr.title,'syndicate_number',pr.syndicate_number,'is_active',pr.is_active,
                                    'location_ids',coalesce((SELECT jsonb_agg(pl.location_id ORDER BY pl.location_id)
                                        FROM practitioner_locations pl WHERE pl.practitioner_id=pr.id AND pl.is_active),'[]'::jsonb))
                                    ORDER BY pr.full_name,pr.id)
                                FROM practitioners pr WHERE pr.org_id=o.id),'[]'::jsonb))
                        INTO v_org FROM organizations o WHERE o.id=p_org;
                        IF NOT FOUND THEN v_reason := 'not_found'; END IF;
                    END IF;
                END IF;
                PERFORM platform.admin_log_write(gen_random_uuid(),v_admin,'figures.view',
                    CASE WHEN v_org IS NOT NULL THEN p_org END,p_org,v_reason IS NULL,v_reason,
                    jsonb_build_object('operation','org.detail'),v_ip,v_agent);
                IF v_reason IS NOT NULL THEN RETURN jsonb_build_object('ok',false,'reason',v_reason); END IF;
                RETURN jsonb_build_object('ok',true,'org',v_org);
            END;
            $$;
            RESET ROLE;
            REVOKE CREATE ON SCHEMA platform FROM clintra_admin_stats;

            GRANT SELECT (id,disabled_at) ON organizations TO clintra_provision;
            GRANT SELECT (id,org_id) ON locations TO clintra_provision;
            GRANT SELECT (id,org_id) ON practitioners TO clintra_provision;
            GRANT SELECT (id,org_id,role,is_active) ON memberships TO clintra_provision;
            GRANT INSERT (op_id,org_id,entity,entity_id,rev,actor_membership_id,device_id,applied_at,client_created_at)
                ON sync_ledger TO clintra_provision;
            GRANT SELECT (id,ip,user_agent) ON platform.admin_sessions TO clintra_admin_provision;

            SET ROLE clintra_provision;
            CREATE OR REPLACE FUNCTION add_practitioner(p jsonb) RETURNS jsonb
            LANGUAGE plpgsql SECURITY DEFINER SET search_path=public,pg_temp AS $$
            DECLARE
                v_org uuid; v_id uuid; v_owner uuid; v_location uuid;
                v_name text; v_title text; v_syndicate text; v_now timestamptz := now();
                v_reason text; v_locations jsonb := '[]'::jsonb;
            BEGIN
                -- This private helper repeats the shape check because its caller
                -- is a privileged role, not a trust boundary for payload data.
                IF p IS NULL OR jsonb_typeof(p)<>'object' THEN
                    RETURN jsonb_build_object('ok',false,'reason','invalid_payload');
                END IF;
                IF NOT p ?& ARRAY['id','org_id','full_name','title','syndicate_number','location_ids','audit_id']
                    OR EXISTS(SELECT 1 FROM jsonb_object_keys(p) k WHERE k NOT IN
                        ('id','org_id','full_name','title','syndicate_number','location_ids','audit_id'))
                    OR coalesce(p->>'id' ~* '^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$',false)=false
                    OR coalesce(p->>'org_id' ~* '^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$',false)=false
                    OR coalesce(p->>'audit_id' ~* '^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$',false)=false
                    OR jsonb_typeof(p->'location_ids')<>'array'
                    THEN RETURN jsonb_build_object('ok',false,'reason','invalid_payload');
                END IF;
                v_org := (p->>'org_id')::uuid;
                v_id := (p->>'id')::uuid;
                v_name := btrim(p->>'full_name');
                v_title := btrim(p->>'title');
                v_syndicate := nullif(btrim(p->>'syndicate_number'),'');
                IF v_name IS NULL OR char_length(v_name) NOT BETWEEN 1 AND 255
                    OR v_title IS NULL OR char_length(v_title)>255
                    OR (v_syndicate IS NOT NULL AND char_length(v_syndicate)>50)
                    OR jsonb_array_length(p->'location_ids')=0
                    OR EXISTS(SELECT 1 FROM jsonb_array_elements(p->'location_ids') x WHERE jsonb_typeof(x)<>'string'
                        OR coalesce(x#>>'{}' ~* '^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$',false)=false)
                    OR (SELECT count(*)<>count(DISTINCT x#>>'{}') FROM jsonb_array_elements(p->'location_ids') x)
                    THEN RETURN jsonb_build_object('ok',false,'reason','invalid_payload');
                END IF;

                SELECT id INTO v_location FROM organizations WHERE id=v_org;
                IF v_location IS NULL THEN
                    RETURN jsonb_build_object('ok',false,'reason','not_found');
                END IF;
                PERFORM pg_advisory_xact_lock(hashtextextended('sync_seq:'||v_org::text,0));
                PERFORM pg_advisory_xact_lock(hashtextextended('practitioner:'||v_id::text,0));
                IF EXISTS(SELECT 1 FROM organizations WHERE id=v_org AND disabled_at IS NOT NULL) THEN
                    v_reason := 'org_disabled';
                ELSIF EXISTS(SELECT 1 FROM jsonb_array_elements_text(p->'location_ids') AS elem(value)
                    WHERE NOT EXISTS(SELECT 1 FROM locations l WHERE l.id=elem.value::uuid AND l.org_id=v_org)) THEN
                    v_reason := 'location_mismatch';
                ELSE
                    SELECT id INTO v_owner FROM memberships
                    WHERE org_id=v_org AND role='owner' AND is_active ORDER BY id LIMIT 1;
                    IF v_owner IS NULL THEN v_reason := 'no_owner'; END IF;
                END IF;
                IF v_reason IS NOT NULL THEN
                    RETURN jsonb_build_object('ok',false,'reason',v_reason,'org_id',v_org);
                END IF;

                IF EXISTS(SELECT 1 FROM practitioners WHERE id=v_id) THEN
                    RETURN jsonb_build_object('ok',false,'reason','unchanged','org_id',v_org);
                END IF;

                BEGIN
                    INSERT INTO practitioners(id,org_id,user_id,full_name,specialty_id,title,is_active,syndicate_number)
                    VALUES(v_id,v_org,NULL,v_name,'04695d92-c09d-4d01-aa36-4cb9adb101a7',v_title,true,v_syndicate);
                    INSERT INTO sync_ledger(op_id,org_id,entity,entity_id,rev,actor_membership_id,device_id,applied_at,client_created_at)
                    VALUES(gen_random_uuid(),v_org,'practitioners',v_id,1,v_owner,NULL,v_now,v_now);
                    FOR v_location IN SELECT elem.value::uuid FROM jsonb_array_elements_text(p->'location_ids') AS elem(value) LOOP
                        DECLARE v_link uuid := gen_random_uuid();
                        BEGIN
                            INSERT INTO practitioner_locations(id,practitioner_id,location_id,is_active)
                            VALUES(v_link,v_id,v_location,true);
                            INSERT INTO sync_ledger(op_id,org_id,entity,entity_id,rev,actor_membership_id,device_id,applied_at,client_created_at)
                            VALUES(gen_random_uuid(),v_org,'practitioner_locations',v_link,1,v_owner,NULL,v_now,v_now);
                            v_locations := v_locations || to_jsonb(v_location);
                        END;
                    END LOOP;
                    INSERT INTO audit_log(id,org_id,actor_membership_id,entity,entity_id,action,before,after,at)
                    VALUES((p->>'audit_id')::uuid,v_org,v_owner,'practitioners',v_id,'create',NULL,
                        jsonb_build_object('id',v_id,'org_id',v_org,'user_id',NULL,'full_name',v_name,
                            'specialty_id','04695d92-c09d-4d01-aa36-4cb9adb101a7','title',v_title,
                            'syndicate_number',v_syndicate,'is_active',true,'rev',1,'location_ids',v_locations),v_now);
                EXCEPTION WHEN integrity_constraint_violation OR string_data_right_truncation THEN
                    RETURN jsonb_build_object('ok',false,'reason','invalid_payload','org_id',v_org);
                END;
                RETURN jsonb_build_object('ok',true,'org_id',v_org,'id',v_id);
            END;
            $$;
            REVOKE EXECUTE ON FUNCTION add_practitioner(jsonb) FROM PUBLIC;
            RESET ROLE;
            GRANT EXECUTE ON FUNCTION add_practitioner(jsonb) TO clintra_admin_provision;

            ALTER TABLE platform.admin_log DROP CONSTRAINT admin_log_action_check;
            ALTER TABLE platform.admin_log ADD CONSTRAINT admin_log_action_check CHECK (action IN
                ('admin.login','admin.logout','admin.password_change','figures.view','org.provision',
                 'code.mint_request','code.mint_approve','device.revoke','org.disable','org.enable',
                 'support.open','cli.provision','cli.mint','cli.revoke','cli.admin_create',
                 'cli.org_disable','cli.org_enable','admin.log_view','practitioner.add'));
            GRANT CREATE ON SCHEMA platform TO clintra_admin_auth;
            SET ROLE clintra_admin_auth;
            CREATE OR REPLACE FUNCTION platform.admin_log_write(p_id uuid, p_admin uuid, p_action text, p_org uuid,
                p_target uuid, p_ok boolean, p_reason text, p_detail jsonb, p_ip inet DEFAULT NULL,
                p_user_agent text DEFAULT NULL) RETURNS void
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, platform, pg_temp AS $$
            BEGIN
                IF p_id IS NULL OR p_ok IS NULL OR p_action IS NULL OR p_action NOT IN (
                    'admin.login','admin.logout','admin.password_change','figures.view','org.provision',
                    'code.mint_request','code.mint_approve','device.revoke','org.disable','org.enable',
                    'support.open','cli.provision','cli.mint','cli.revoke','cli.admin_create',
                    'cli.org_disable','cli.org_enable','admin.log_view','practitioner.add')
                    OR (p_detail IS NOT NULL AND jsonb_typeof(p_detail) <> 'object') THEN
                    RAISE EXCEPTION 'invalid admin log payload' USING ERRCODE='22023';
                END IF;
                INSERT INTO platform.admin_log (id,admin_user_id,action,org_id,target_id,succeeded,reason,detail,ip,user_agent)
                VALUES (p_id,p_admin,p_action,p_org,p_target,p_ok,p_reason,coalesce(p_detail,'{}'::jsonb),p_ip,left(p_user_agent,400));
            EXCEPTION WHEN unique_violation OR foreign_key_violation THEN
                RAISE EXCEPTION 'invalid admin log identifiers' USING ERRCODE='22023';
            END;
            $$;
            RESET ROLE;
            REVOKE CREATE ON SCHEMA platform FROM clintra_admin_auth;

            GRANT CREATE ON SCHEMA platform TO clintra_admin_provision;
            SET ROLE clintra_admin_provision;
            CREATE OR REPLACE FUNCTION platform.admin_add_practitioner(p_session uuid,p_otp text,p_payload jsonb,p_log_id uuid)
            RETURNS jsonb LANGUAGE plpgsql SECURITY DEFINER SET search_path=public,platform,pg_temp AS $$
            DECLARE
                v_state jsonb := platform.admin_session_actor(p_session,p_otp,true);
                v_admin uuid := (v_state->>'admin_user_id')::uuid;
                v_reason text := v_state->>'reason';
                v_org uuid; v_id uuid; v_ip inet; v_agent text; v_result jsonb;
            BEGIN
                SELECT ip,user_agent INTO v_ip,v_agent FROM platform.admin_sessions WHERE id=p_session;
                IF v_reason IS NULL THEN
                    IF p_payload IS NULL OR jsonb_typeof(p_payload)<>'object' THEN
                        v_reason := 'invalid_payload';
                    ELSIF NOT p_payload ?& ARRAY['id','org_id','full_name','title','syndicate_number','location_ids','audit_id']
                        OR EXISTS(SELECT 1 FROM jsonb_object_keys(p_payload) k WHERE k NOT IN
                            ('id','org_id','full_name','title','syndicate_number','location_ids','audit_id'))
                        OR jsonb_typeof(p_payload->'id')<>'string'
                        OR jsonb_typeof(p_payload->'org_id')<>'string'
                        OR jsonb_typeof(p_payload->'audit_id')<>'string'
                        OR jsonb_typeof(p_payload->'full_name')<>'string'
                        OR jsonb_typeof(p_payload->'title')<>'string'
                        OR jsonb_typeof(p_payload->'syndicate_number') NOT IN ('string','null')
                        OR jsonb_typeof(p_payload->'location_ids')<>'array'
                        OR coalesce(p_payload->>'id' ~* '^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$',false)=false
                        OR coalesce(p_payload->>'org_id' ~* '^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$',false)=false
                        OR coalesce(p_payload->>'audit_id' ~* '^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$',false)=false
                        THEN v_reason := 'invalid_payload';
                    ELSE
                        v_org := (p_payload->>'org_id')::uuid;
                        v_id := (p_payload->>'id')::uuid;
                        IF char_length(btrim(p_payload->>'full_name')) NOT BETWEEN 1 AND 255
                            OR char_length(btrim(p_payload->>'title'))>255
                            OR char_length(btrim(p_payload->>'syndicate_number'))>50
                            OR jsonb_array_length(p_payload->'location_ids')=0
                            OR EXISTS(SELECT 1 FROM jsonb_array_elements(p_payload->'location_ids') x
                                WHERE jsonb_typeof(x)<>'string' OR
                                coalesce(x#>>'{}' ~* '^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$',false)=false)
                            OR (SELECT count(*)<>count(DISTINCT x#>>'{}')
                                FROM jsonb_array_elements(p_payload->'location_ids') x)
                            THEN v_reason := 'invalid_payload';
                        END IF;
                    END IF;
                END IF;
                IF v_reason IS NULL THEN
                    v_result := add_practitioner(p_payload);
                    IF NOT (v_result->>'ok')::boolean THEN v_reason := v_result->>'reason'; END IF;
                    IF v_reason='not_found' THEN v_org := NULL; END IF;
                END IF;
                PERFORM platform.admin_log_write(coalesce(p_log_id,gen_random_uuid()),v_admin,'practitioner.add',v_org,
                    CASE WHEN v_reason='not_found' THEN (p_payload->>'org_id')::uuid ELSE v_id END,
                    v_reason IS NULL,v_reason,v_state,v_ip,v_agent);
                IF v_reason IS NOT NULL THEN RETURN jsonb_build_object('ok',false,'reason',v_reason)
                    || CASE WHEN coalesce((v_state->>'all_sessions_ended')::boolean,false)
                        THEN jsonb_build_object('all_sessions_ended',true) ELSE '{}'::jsonb END; END IF;
                RETURN jsonb_build_object('ok',true,'id',v_id);
            END;
            $$;
            REVOKE EXECUTE ON FUNCTION platform.admin_add_practitioner(uuid,text,jsonb,uuid) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION platform.admin_add_practitioner(uuid,text,jsonb,uuid) TO clintra_admin_app;
            RESET ROLE;
            REVOKE CREATE ON SCHEMA platform FROM clintra_admin_provision;
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            SET ROLE clintra_admin_provision;
            DROP FUNCTION platform.admin_add_practitioner(uuid,text,jsonb,uuid);
            RESET ROLE;
            SET ROLE clintra_provision;
            DROP FUNCTION add_practitioner(jsonb);
            RESET ROLE;
            GRANT CREATE ON SCHEMA platform TO clintra_admin_auth;
            SET ROLE clintra_admin_auth;
            CREATE OR REPLACE FUNCTION platform.admin_log_write(p_id uuid, p_admin uuid, p_action text, p_org uuid,
                p_target uuid, p_ok boolean, p_reason text, p_detail jsonb, p_ip inet DEFAULT NULL,
                p_user_agent text DEFAULT NULL) RETURNS void
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, platform, pg_temp AS $$
            BEGIN
                IF p_id IS NULL OR p_ok IS NULL OR p_action IS NULL OR p_action NOT IN (
                    'admin.login','admin.logout','admin.password_change','figures.view','org.provision',
                    'code.mint_request','code.mint_approve','device.revoke','org.disable','org.enable',
                    'support.open','cli.provision','cli.mint','cli.revoke','cli.admin_create',
                    'cli.org_disable','cli.org_enable','admin.log_view')
                    OR (p_detail IS NOT NULL AND jsonb_typeof(p_detail) <> 'object') THEN
                    RAISE EXCEPTION 'invalid admin log payload' USING ERRCODE='22023';
                END IF;
                INSERT INTO platform.admin_log (id,admin_user_id,action,org_id,target_id,succeeded,reason,detail,ip,user_agent)
                VALUES (p_id,p_admin,p_action,p_org,p_target,p_ok,p_reason,coalesce(p_detail,'{}'::jsonb),p_ip,left(p_user_agent,400));
            EXCEPTION WHEN unique_violation OR foreign_key_violation THEN
                RAISE EXCEPTION 'invalid admin log identifiers' USING ERRCODE='22023';
            END;
            $$;
            RESET ROLE;
            REVOKE CREATE ON SCHEMA platform FROM clintra_admin_auth;
            ALTER TABLE platform.admin_log DROP CONSTRAINT admin_log_action_check;
            ALTER TABLE platform.admin_log ADD CONSTRAINT admin_log_action_check CHECK (action IN
                ('admin.login','admin.logout','admin.password_change','figures.view','org.provision',
                 'code.mint_request','code.mint_approve','device.revoke','org.disable','org.enable',
                 'support.open','cli.provision','cli.mint','cli.revoke','cli.admin_create',
                 'cli.org_disable','cli.org_enable','admin.log_view')) NOT VALID;
            GRANT CREATE ON SCHEMA platform TO clintra_admin_stats;
            SET ROLE clintra_admin_stats;
            CREATE OR REPLACE FUNCTION platform.admin_org_detail(p_session uuid, p_org uuid) RETURNS jsonb
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, platform, pg_temp AS $$
            DECLARE
                v_state jsonb := platform.admin_session_actor(p_session,NULL,false);
                v_admin uuid := (v_state->>'admin_user_id')::uuid;
                v_reason text := v_state->>'reason';
                v_ip inet; v_agent text; v_org jsonb;
            BEGIN
                SELECT s.ip,s.user_agent INTO v_ip,v_agent FROM platform.admin_sessions s WHERE s.id=p_session;
                IF v_reason IS NULL THEN
                    IF p_org IS NULL THEN v_reason := 'invalid_payload';
                    ELSE
                        SELECT jsonb_build_object('id',o.id,'name',o.name,'disabled_at',o.disabled_at,
                            'disabled_reason',o.disabled_reason,'locations',coalesce((
                                SELECT jsonb_agg(jsonb_build_object('id',l.id,'name',l.name) ORDER BY l.name,l.id)
                                FROM locations l WHERE l.org_id=o.id),'[]'::jsonb))
                        INTO v_org FROM organizations o WHERE o.id=p_org;
                        IF NOT FOUND THEN v_reason := 'not_found'; END IF;
                    END IF;
                END IF;
                PERFORM platform.admin_log_write(gen_random_uuid(),v_admin,'figures.view',
                    CASE WHEN v_org IS NOT NULL THEN p_org END,p_org,v_reason IS NULL,v_reason,
                    jsonb_build_object('operation','org.detail'),v_ip,v_agent);
                IF v_reason IS NOT NULL THEN RETURN jsonb_build_object('ok',false,'reason',v_reason); END IF;
                RETURN jsonb_build_object('ok',true,'org',v_org);
            END;
            $$;
            RESET ROLE;
            REVOKE CREATE ON SCHEMA platform FROM clintra_admin_stats;
            REVOKE SELECT (id,ip,user_agent) ON platform.admin_sessions FROM clintra_admin_provision;
            REVOKE INSERT (op_id,org_id,entity,entity_id,rev,actor_membership_id,device_id,applied_at,client_created_at)
                ON sync_ledger FROM clintra_provision;
            REVOKE SELECT (id,org_id,role,is_active) ON memberships FROM clintra_provision;
            REVOKE SELECT (id,org_id) ON practitioners FROM clintra_provision;
            REVOKE SELECT (id,org_id) ON locations FROM clintra_provision;
            REVOKE SELECT (id,disabled_at) ON organizations FROM clintra_provision;
            REVOKE SELECT (practitioner_id,location_id,is_active) ON practitioner_locations FROM clintra_admin_stats;
            REVOKE SELECT (id,full_name,title,syndicate_number) ON practitioners FROM clintra_admin_stats;
            DROP TRIGGER practitioner_locations_enforce_rev ON practitioner_locations;
            -- Keep rev and nullable device_id so already accepted platform
            -- changes and their ledger history remain readable after rollback.
        SQL);
    }
};

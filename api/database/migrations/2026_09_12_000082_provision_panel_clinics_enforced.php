<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A clinic the panel provisions starts with identity enforced
 * (provision_organization's identity_enforced): the owner creates their
 * account on the clinic's first device. Existing clinics are unchanged.
 *
 * platform.admin_provision_organization is written in full, before and
 * after, so a database holding an older body of it converges too. No grant
 * changes.
 */
return new class extends Migration
{
    private const PANEL_BEFORE = <<<'SQL'
        CREATE OR REPLACE FUNCTION platform.admin_provision_organization(p_session uuid, p_otp text, p_payload jsonb, p_log_id uuid)
         RETURNS jsonb
         LANGUAGE plpgsql
         SECURITY DEFINER
         SET search_path TO 'public', 'platform', 'pg_temp'
        AS $function$
         DECLARE
         v_state jsonb := platform.admin_session_actor(p_session,p_otp,true);
         v_admin uuid := (v_state->>'admin_user_id')::uuid;
         v_reason text := v_state->>'reason';
         v_ip inet; v_agent text; v_org uuid; v_location uuid; v_user uuid;
         v_practitioner uuid; v_name text; v_payload jsonb;
         v_result jsonb; v_conflict_message text; v_existing_owner_name text;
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
         'owner_name','owner_phone','activation_code_hash','owner_existing_confirmed'))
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
         OR (p_payload ? 'owner_existing_confirmed' AND jsonb_typeof(p_payload->'owner_existing_confirmed')<>'boolean')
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
         'owner_existing_confirmed',coalesce((p_payload->>'owner_existing_confirmed')::boolean,false),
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
         GET STACKED DIAGNOSTICS v_conflict_message = MESSAGE_TEXT, v_existing_owner_name = PG_EXCEPTION_DETAIL;
         v_reason := CASE WHEN v_conflict_message='owner_phone_exists' THEN 'owner_phone_exists' ELSE 'unchanged' END;
         END;
         IF v_reason IS NOT NULL THEN v_org := NULL; END IF;
         END IF;
         PERFORM platform.admin_log_write(coalesce(p_log_id,gen_random_uuid()),v_admin,'org.provision',
         v_org,v_org,v_reason IS NULL,v_reason,
         jsonb_build_object('clinic_name',v_name),v_ip,v_agent);
         IF v_reason IS NOT NULL THEN
         RETURN jsonb_build_object('ok',false,'reason',v_reason) ||
         CASE WHEN v_reason='owner_phone_exists' THEN jsonb_build_object('name',v_existing_owner_name) ELSE '{}'::jsonb END ||
         CASE WHEN coalesce((v_state->>'all_sessions_ended')::boolean,false)
         THEN jsonb_build_object('all_sessions_ended',true) ELSE '{}'::jsonb END;
         END IF;
         RETURN jsonb_build_object('ok',true,'id',v_org);
         END;
         $function$
        SQL;

    private const PANEL_AFTER = <<<'SQL'
        CREATE OR REPLACE FUNCTION platform.admin_provision_organization(p_session uuid, p_otp text, p_payload jsonb, p_log_id uuid)
         RETURNS jsonb
         LANGUAGE plpgsql
         SECURITY DEFINER
         SET search_path TO 'public', 'platform', 'pg_temp'
        AS $function$
         DECLARE
         v_state jsonb := platform.admin_session_actor(p_session,p_otp,true);
         v_admin uuid := (v_state->>'admin_user_id')::uuid;
         v_reason text := v_state->>'reason';
         v_ip inet; v_agent text; v_org uuid; v_location uuid; v_user uuid;
         v_practitioner uuid; v_name text; v_payload jsonb;
         v_result jsonb; v_conflict_message text; v_existing_owner_name text;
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
         'owner_name','owner_phone','activation_code_hash','owner_existing_confirmed'))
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
         OR (p_payload ? 'owner_existing_confirmed' AND jsonb_typeof(p_payload->'owner_existing_confirmed')<>'boolean')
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
         'owner_existing_confirmed',coalesce((p_payload->>'owner_existing_confirmed')::boolean,false),
         'practitioner_id',v_practitioner,'practitioner_org_id',v_org,
         'practitioner_full_name',p_payload->>'practitioner_full_name',
         'practitioner_title',p_payload->>'practitioner_title',
         'practitioner_syndicate_number',p_payload->>'practitioner_syndicate_number',
         'specialty_id',NULL,'practitioner_location_id',gen_random_uuid(),
         'membership_id',gen_random_uuid(),'membership_org_id',v_org,
         'role','owner','location_scope','all','practitioner_scope','all',
         'pin_hash',NULL,'pin_salt',NULL,'identity_enforced',true,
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
         GET STACKED DIAGNOSTICS v_conflict_message = MESSAGE_TEXT, v_existing_owner_name = PG_EXCEPTION_DETAIL;
         v_reason := CASE WHEN v_conflict_message='owner_phone_exists' THEN 'owner_phone_exists' ELSE 'unchanged' END;
         END;
         IF v_reason IS NOT NULL THEN v_org := NULL; END IF;
         END IF;
         PERFORM platform.admin_log_write(coalesce(p_log_id,gen_random_uuid()),v_admin,'org.provision',
         v_org,v_org,v_reason IS NULL,v_reason,
         jsonb_build_object('clinic_name',v_name),v_ip,v_agent);
         IF v_reason IS NOT NULL THEN
         RETURN jsonb_build_object('ok',false,'reason',v_reason) ||
         CASE WHEN v_reason='owner_phone_exists' THEN jsonb_build_object('name',v_existing_owner_name) ELSE '{}'::jsonb END ||
         CASE WHEN coalesce((v_state->>'all_sessions_ended')::boolean,false)
         THEN jsonb_build_object('all_sessions_ended',true) ELSE '{}'::jsonb END;
         END IF;
         RETURN jsonb_build_object('ok',true,'id',v_org);
         END;
         $function$
        SQL;

    public function up(): void
    {
        DB::unprepared(self::PANEL_AFTER);
    }

    public function down(): void
    {
        DB::unprepared(self::PANEL_BEFORE);
    }
};

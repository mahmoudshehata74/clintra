<?php

use App\Support\Migrations\FunctionDefinitionPatch;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Tenant scope, third step (docs/schema.md, "users"): a users row belongs to
 * one organization.
 *
 * users gains org_id (NOT NULL, references organizations), phone becomes
 * unique per organization, and memberships / practitioners name their user
 * through (user_id, org_id). The policy reads org_id = current_org().
 *
 * add_staff_member and provision_organization find or create the user inside
 * the organization being written to: a phone another organization knows is
 * handled exactly like a new phone (a new user, with the id the caller sent).
 *
 * Existing data: a user named by memberships or practitioners of several
 * organizations is split into one row per organization (the organization that
 * created it, by its audit row, keeps the original id; the others get copies
 * and their rows are re-pointed). A user nothing names cannot be placed, so
 * the migration refuses to run while one exists. down() merges the rows of
 * one phone back into one user. Both data steps run as clintra_rls, which
 * bypasses row level security, with the column grants they need for that
 * step only.
 */
return new class extends Migration
{
    private const STAFF_BEFORE = <<<'SQL'
                -- 6. The user: an existing phone links its user (whose id is
                -- all that is ever returned about it); a new phone gets the
                -- payload's user id. One membership per user per organization.
                SELECT id INTO v_user_id FROM users WHERE phone = v_phone;
        SQL;

    private const STAFF_AFTER = <<<'SQL'
                -- 6. The user, inside the caller's organization: a phone
                -- already there links its user; any other phone (one another
                -- organization knows included) gets a new user with the
                -- payload's id. One membership per user per organization.
                SELECT id INTO v_user_id FROM users WHERE org_id = v_org_id AND phone = v_phone;
        SQL;

    private const STAFF_INSERT_BEFORE = <<<'SQL'
                    INSERT INTO users (id, full_name, phone, email, is_active)
                    VALUES (v_user_id, v_display_name, v_phone, NULL, true);
        SQL;

    private const STAFF_INSERT_AFTER = <<<'SQL'
                    INSERT INTO users (id, org_id, full_name, phone, email, is_active)
                    VALUES (v_user_id, v_org_id, v_display_name, v_phone, NULL, true);
        SQL;

    /**
     * provision_organization as 000070 left it on a database migrated from
     * scratch; down() restores this definition. A database that ran an
     * earlier 000067 holds an older body, so the function is defined here in
     * full rather than patched.
     */
    private const PROVISION_BEFORE = <<<'SQL'
        CREATE OR REPLACE FUNCTION public.provision_organization(payload jsonb)
         RETURNS jsonb
         LANGUAGE plpgsql
         SECURITY DEFINER
         SET search_path TO 'public', 'pg_temp'
        AS $function$
         DECLARE
         v_allowed_keys text[] := ARRAY[
         'org_id', 'org_name', 'plan_tier', 'org_specialty',
         'location_id', 'location_name', 'location_address', 'location_phone', 'location_org_id',
         'user_id', 'user_full_name', 'user_phone',
         'practitioner_id', 'practitioner_title', 'practitioner_org_id', 'specialty_id',
         'practitioner_full_name', 'practitioner_syndicate_number',
         'practitioner_location_id',
         'membership_id', 'membership_org_id', 'role', 'location_scope', 'practitioner_scope',
         'pin_hash', 'pin_salt', 'owner_existing_confirmed',
         'activation_code_id', 'activation_code_hash', 'activation_code_expires_at',
         'audit_organization_id', 'audit_location_id', 'audit_user_id', 'audit_practitioner_id',
         'audit_practitioner_location_id', 'audit_membership_id', 'audit_activation_code_id'
         ];
         v_unknown_keys text[];
         v_key text;

         v_org_id uuid;
         v_org_name text;
         v_plan_tier text;
         v_location_id uuid;
         v_location_name text;
         v_location_address text;
         v_location_phone text;
         v_user_id uuid;
         v_user_full_name text;
         v_user_phone text;
         v_user_is_new boolean := true;
         v_existing_owner_name text;
         v_existing_user_id uuid;
         v_practitioner_id uuid;
         v_practitioner_title text;
         v_practitioner_full_name text;
         v_practitioner_syndicate text;
         v_specialty_id uuid;
         v_practitioner_location_id uuid;
         v_membership_id uuid;
         v_pin_hash text;
         v_pin_salt text;
         v_activation_code_id uuid;
         v_activation_code_hash text;
         v_activation_code_expires_at timestamptz;
         v_now timestamptz := now();
         BEGIN
         SELECT array_agg(k) INTO v_unknown_keys
         FROM jsonb_object_keys(payload) AS k
         WHERE k <> ALL (v_allowed_keys);

         IF v_unknown_keys IS NOT NULL THEN
         RAISE EXCEPTION 'provision_organization: unknown payload key(s): %', array_to_string(v_unknown_keys, ', ')
         USING ERRCODE = '22023';
         END IF;

         FOREACH v_key IN ARRAY v_allowed_keys LOOP
         IF (v_key NOT IN ('org_specialty','practitioner_full_name','practitioner_syndicate_number','owner_existing_confirmed')
         AND NOT jsonb_exists(payload, v_key))
         OR (v_key NOT IN ('org_specialty','practitioner_full_name','practitioner_syndicate_number','specialty_id','pin_hash','pin_salt','owner_existing_confirmed')
         AND jsonb_typeof(payload -> v_key) = 'null') THEN
         RAISE EXCEPTION 'provision_organization: missing or null required key "%"', v_key
         USING ERRCODE = '22023';
         END IF;
         END LOOP;

         IF payload ? 'owner_existing_confirmed' AND jsonb_typeof(payload->'owner_existing_confirmed') <> 'boolean' THEN
         RAISE EXCEPTION 'provision_organization: owner_existing_confirmed must be boolean' USING ERRCODE='22023';
         END IF;
         IF payload->>'role' <> 'owner' THEN
         RAISE EXCEPTION 'provision_organization: role must be "owner"' USING ERRCODE = '22023';
         END IF;
         IF payload->>'location_scope' <> 'all' THEN
         RAISE EXCEPTION 'provision_organization: location_scope must be "all"' USING ERRCODE = '22023';
         END IF;
         IF payload->>'practitioner_scope' <> 'all' THEN
         RAISE EXCEPTION 'provision_organization: practitioner_scope must be "all"' USING ERRCODE = '22023';
         END IF;

         IF (jsonb_typeof(payload->'pin_hash')='null') IS DISTINCT FROM
         (jsonb_typeof(payload->'pin_salt')='null') THEN
         RAISE EXCEPTION 'provision_organization: PIN hash and salt must both be null or both be set' USING ERRCODE='22023';
         END IF;
         IF jsonb_typeof(payload->'pin_hash')<>'null' AND payload->>'pin_hash' !~ '^[0-9a-f]{64}$' THEN
         RAISE EXCEPTION 'provision_organization: pin_hash must be 64 lowercase hex characters' USING ERRCODE = '22023';
         END IF;
         IF jsonb_typeof(payload->'pin_salt')<>'null' AND payload->>'pin_salt' !~ '^[0-9a-f]{32}$' THEN
         RAISE EXCEPTION 'provision_organization: pin_salt must be 32 lowercase hex characters' USING ERRCODE = '22023';
         END IF;

         IF payload->>'activation_code_hash' !~ '^[0-9a-f]{64}$' THEN
         RAISE EXCEPTION 'provision_organization: activation_code_hash must be 64 lowercase hex characters' USING ERRCODE = '22023';
         END IF;

         IF payload->>'location_phone' !~ '^\+[1-9]\d{1,14}$' THEN
         RAISE EXCEPTION 'provision_organization: location_phone must be a non-empty E.164 number' USING ERRCODE = '22023';
         END IF;
         IF payload->>'user_phone' !~ '^\+[1-9]\d{1,14}$' THEN
         RAISE EXCEPTION 'provision_organization: user_phone must be a non-empty E.164 number' USING ERRCODE = '22023';
         END IF;

         v_specialty_id := (payload->>'specialty_id')::uuid;
         IF v_specialty_id IS NULL THEN
         SELECT id INTO v_specialty_id FROM specialty_templates
         WHERE key='general' AND org_id IS NULL ORDER BY id LIMIT 1;
         IF NOT FOUND THEN
         RETURN jsonb_build_object('ok', false, 'reason', 'template_missing');
         END IF;
         END IF;
         IF NOT EXISTS (
         SELECT 1 FROM specialty_templates
         WHERE id = v_specialty_id AND org_id IS NULL
         ) THEN
         RAISE EXCEPTION 'provision_organization: specialty_id must reference an existing system-wide specialty_templates row' USING ERRCODE = '22023';
         END IF;

         v_org_id := (payload->>'org_id')::uuid;

         IF (payload->>'location_org_id')::uuid <> v_org_id
         OR (payload->>'practitioner_org_id')::uuid <> v_org_id
         OR (payload->>'membership_org_id')::uuid <> v_org_id
         THEN
         RAISE EXCEPTION 'provision_organization: location_org_id, practitioner_org_id and membership_org_id must all equal org_id' USING ERRCODE = '22023';
         END IF;

         v_activation_code_expires_at := (payload->>'activation_code_expires_at')::timestamptz;
         IF v_activation_code_expires_at <= v_now THEN
         RAISE EXCEPTION 'provision_organization: activation_code_expires_at must be in the future' USING ERRCODE = '22023';
         END IF;

         v_org_name := payload->>'org_name';
         v_plan_tier := payload->>'plan_tier';
         v_location_id := (payload->>'location_id')::uuid;
         v_location_name := payload->>'location_name';
         v_location_address := payload->>'location_address';
         v_location_phone := payload->>'location_phone';
         v_user_full_name := payload->>'user_full_name';
         v_user_phone := payload->>'user_phone';
         v_practitioner_id := (payload->>'practitioner_id')::uuid;
         v_practitioner_title := payload->>'practitioner_title';
         v_practitioner_full_name := coalesce(payload->>'practitioner_full_name',v_user_full_name);
         v_practitioner_syndicate := nullif(btrim(payload->>'practitioner_syndicate_number'),'');
         IF char_length(btrim(v_practitioner_full_name)) NOT BETWEEN 1 AND 255
         OR (v_practitioner_syndicate IS NOT NULL AND char_length(v_practitioner_syndicate)>50) THEN
         RAISE EXCEPTION 'provision_organization: invalid practitioner details' USING ERRCODE='22023';
         END IF;
         v_practitioner_location_id := (payload->>'practitioner_location_id')::uuid;
         v_membership_id := (payload->>'membership_id')::uuid;
         v_pin_hash := payload->>'pin_hash';
         v_pin_salt := payload->>'pin_salt';
         v_activation_code_id := (payload->>'activation_code_id')::uuid;
         v_activation_code_hash := payload->>'activation_code_hash';

         INSERT INTO organizations (id, name, plan_tier, specialty, created_at)
         VALUES (v_org_id, v_org_name, v_plan_tier, coalesce(payload->>'org_specialty','general'), v_now);

         INSERT INTO locations (id, org_id, name, address, phone, is_active)
         VALUES (v_location_id, v_org_id, v_location_name, v_location_address, v_location_phone, true);

         SELECT id, full_name INTO v_existing_user_id, v_existing_owner_name FROM users WHERE phone = v_user_phone;
         IF FOUND THEN
         IF payload ? 'owner_existing_confirmed' AND payload->>'owner_existing_confirmed' = 'false' THEN
         RAISE EXCEPTION 'owner_phone_exists' USING ERRCODE='CL409', DETAIL=v_existing_owner_name;
         END IF;
         v_user_id := v_existing_user_id;
         v_user_is_new := false;
         ELSE
         v_user_id := (payload->>'user_id')::uuid;
         INSERT INTO users (id, full_name, phone, email, is_active)
         VALUES (v_user_id, v_user_full_name, v_user_phone, NULL, true)
         ON CONFLICT (phone) DO NOTHING;
         IF NOT FOUND THEN
         SELECT id, full_name INTO STRICT v_user_id, v_existing_owner_name FROM users WHERE phone = v_user_phone;
         IF payload ? 'owner_existing_confirmed' AND payload->>'owner_existing_confirmed' = 'false' THEN
         RAISE EXCEPTION 'owner_phone_exists' USING ERRCODE='CL409', DETAIL=v_existing_owner_name;
         END IF;
         v_user_is_new := false;
         END IF;
         END IF;

         INSERT INTO practitioners (id, org_id, user_id, full_name, specialty_id, title, is_active, syndicate_number)
         VALUES (v_practitioner_id, v_org_id,
         CASE WHEN payload ? 'practitioner_full_name' THEN NULL ELSE v_user_id END,
         v_practitioner_full_name, v_specialty_id, v_practitioner_title, true, v_practitioner_syndicate);

         INSERT INTO practitioner_locations (id, practitioner_id, location_id, is_active)
         VALUES (v_practitioner_location_id, v_practitioner_id, v_location_id, true);

         INSERT INTO memberships (
         id, user_id, org_id, role, location_scope, practitioner_scope,
         practitioner_id, pin_hash, pin_salt, is_active
         )
         VALUES (
         v_membership_id, v_user_id, v_org_id,
         'owner', 'all', 'all', NULL,
         v_pin_hash, v_pin_salt, true
         );

         INSERT INTO activation_codes (id, org_id, location_id, code_hash, expires_at, used_at, used_by_device_id, created_at)
         VALUES (v_activation_code_id, v_org_id, v_location_id, v_activation_code_hash, v_activation_code_expires_at, NULL, NULL, v_now)
         ON CONFLICT DO NOTHING;
         IF NOT FOUND THEN
         RAISE EXCEPTION 'provision_organization: activation code already exists' USING ERRCODE='CL409';
         END IF;

         -- seq is no longer computed here — omitted from every
         -- INSERT INTO audit_log below, so Postgres assigns it via
         -- the identity column's own sequence (atomic under
         -- concurrency, unlike the SELECT MAX(seq)+1 this replaces).
         INSERT INTO audit_log (id, org_id, actor_membership_id, entity, entity_id, action, before, after, at)
         VALUES (
         (payload->>'audit_organization_id')::uuid, v_org_id, v_membership_id, 'organizations', v_org_id, 'create', NULL,
         jsonb_build_object('id', v_org_id, 'name', v_org_name, 'plan_tier', v_plan_tier, 'specialty', coalesce(payload->>'org_specialty','general'), 'created_at', v_now),
         v_now
         );

         INSERT INTO audit_log (id, org_id, actor_membership_id, entity, entity_id, action, before, after, at)
         VALUES (
         (payload->>'audit_location_id')::uuid, v_org_id, v_membership_id, 'locations', v_location_id, 'create', NULL,
         jsonb_build_object(
         'id', v_location_id, 'org_id', v_org_id, 'name', v_location_name,
         'address', v_location_address, 'phone', v_location_phone, 'is_active', true
         ),
         v_now
         );

         IF v_user_is_new THEN
         INSERT INTO audit_log (id, org_id, actor_membership_id, entity, entity_id, action, before, after, at)
         VALUES (
         (payload->>'audit_user_id')::uuid, v_org_id, v_membership_id, 'users', v_user_id, 'create', NULL,
         jsonb_build_object('id', v_user_id, 'full_name', v_user_full_name, 'phone', v_user_phone, 'email', NULL, 'is_active', true),
         v_now
         );
         END IF;

         INSERT INTO audit_log (id, org_id, actor_membership_id, entity, entity_id, action, before, after, at)
         VALUES (
         (payload->>'audit_practitioner_id')::uuid, v_org_id, v_membership_id, 'practitioners', v_practitioner_id, 'create', NULL,
         jsonb_build_object(
         'id', v_practitioner_id, 'org_id', v_org_id, 'user_id', CASE WHEN payload ? 'practitioner_full_name' THEN NULL ELSE v_user_id END,
         'full_name', v_practitioner_full_name,
         'specialty_id', v_specialty_id, 'title', v_practitioner_title,
         'syndicate_number', v_practitioner_syndicate, 'is_active', true
         ),
         v_now
         );

         INSERT INTO audit_log (id, org_id, actor_membership_id, entity, entity_id, action, before, after, at)
         VALUES (
         (payload->>'audit_practitioner_location_id')::uuid, v_org_id, v_membership_id, 'practitioner_locations', v_practitioner_location_id, 'create', NULL,
         jsonb_build_object('id', v_practitioner_location_id, 'practitioner_id', v_practitioner_id, 'location_id', v_location_id, 'is_active', true),
         v_now
         );

         INSERT INTO audit_log (id, org_id, actor_membership_id, entity, entity_id, action, before, after, at)
         VALUES (
         (payload->>'audit_membership_id')::uuid, v_org_id, v_membership_id, 'memberships', v_membership_id, 'create', NULL,
         jsonb_build_object(
         'id', v_membership_id, 'user_id', v_user_id, 'org_id', v_org_id, 'role', 'owner',
         'location_scope', 'all', 'practitioner_scope', 'all', 'practitioner_id', NULL, 'is_active', true
         ),
         v_now
         );

         INSERT INTO audit_log (id, org_id, actor_membership_id, entity, entity_id, action, before, after, at)
         VALUES (
         (payload->>'audit_activation_code_id')::uuid, v_org_id, v_membership_id, 'activation_codes', v_activation_code_id, 'create', NULL,
         jsonb_build_object(
         'id', v_activation_code_id, 'org_id', v_org_id, 'location_id', v_location_id,
         'expires_at', v_activation_code_expires_at, 'used_at', NULL, 'used_by_device_id', NULL
         ),
         v_now
         );

         RETURN jsonb_build_object(
         'organization_id', v_org_id,
         'location_id', v_location_id,
         'user_id', v_user_id,
         'user_is_new', v_user_is_new,
         'practitioner_id', v_practitioner_id,
         'practitioner_location_id', v_practitioner_location_id,
         'membership_id', v_membership_id,
         'activation_code_id', v_activation_code_id
         );
         END;
         $function$
        SQL;

    /** The owner is always a new user of the new organization; owner_existing_confirmed is accepted and has no effect. */
    private const PROVISION_AFTER = <<<'SQL'
        CREATE OR REPLACE FUNCTION public.provision_organization(payload jsonb)
         RETURNS jsonb
         LANGUAGE plpgsql
         SECURITY DEFINER
         SET search_path TO 'public', 'pg_temp'
        AS $function$
         DECLARE
         v_allowed_keys text[] := ARRAY[
         'org_id', 'org_name', 'plan_tier', 'org_specialty',
         'location_id', 'location_name', 'location_address', 'location_phone', 'location_org_id',
         'user_id', 'user_full_name', 'user_phone',
         'practitioner_id', 'practitioner_title', 'practitioner_org_id', 'specialty_id',
         'practitioner_full_name', 'practitioner_syndicate_number',
         'practitioner_location_id',
         'membership_id', 'membership_org_id', 'role', 'location_scope', 'practitioner_scope',
         'pin_hash', 'pin_salt', 'owner_existing_confirmed',
         'activation_code_id', 'activation_code_hash', 'activation_code_expires_at',
         'audit_organization_id', 'audit_location_id', 'audit_user_id', 'audit_practitioner_id',
         'audit_practitioner_location_id', 'audit_membership_id', 'audit_activation_code_id'
         ];
         v_unknown_keys text[];
         v_key text;

         v_org_id uuid;
         v_org_name text;
         v_plan_tier text;
         v_location_id uuid;
         v_location_name text;
         v_location_address text;
         v_location_phone text;
         v_user_id uuid;
         v_user_full_name text;
         v_user_phone text;
         v_user_is_new boolean := true;
         v_existing_owner_name text;
         v_existing_user_id uuid;
         v_practitioner_id uuid;
         v_practitioner_title text;
         v_practitioner_full_name text;
         v_practitioner_syndicate text;
         v_specialty_id uuid;
         v_practitioner_location_id uuid;
         v_membership_id uuid;
         v_pin_hash text;
         v_pin_salt text;
         v_activation_code_id uuid;
         v_activation_code_hash text;
         v_activation_code_expires_at timestamptz;
         v_now timestamptz := now();
         BEGIN
         SELECT array_agg(k) INTO v_unknown_keys
         FROM jsonb_object_keys(payload) AS k
         WHERE k <> ALL (v_allowed_keys);

         IF v_unknown_keys IS NOT NULL THEN
         RAISE EXCEPTION 'provision_organization: unknown payload key(s): %', array_to_string(v_unknown_keys, ', ')
         USING ERRCODE = '22023';
         END IF;

         FOREACH v_key IN ARRAY v_allowed_keys LOOP
         IF (v_key NOT IN ('org_specialty','practitioner_full_name','practitioner_syndicate_number','owner_existing_confirmed')
         AND NOT jsonb_exists(payload, v_key))
         OR (v_key NOT IN ('org_specialty','practitioner_full_name','practitioner_syndicate_number','specialty_id','pin_hash','pin_salt','owner_existing_confirmed')
         AND jsonb_typeof(payload -> v_key) = 'null') THEN
         RAISE EXCEPTION 'provision_organization: missing or null required key "%"', v_key
         USING ERRCODE = '22023';
         END IF;
         END LOOP;

         IF payload ? 'owner_existing_confirmed' AND jsonb_typeof(payload->'owner_existing_confirmed') <> 'boolean' THEN
         RAISE EXCEPTION 'provision_organization: owner_existing_confirmed must be boolean' USING ERRCODE='22023';
         END IF;
         IF payload->>'role' <> 'owner' THEN
         RAISE EXCEPTION 'provision_organization: role must be "owner"' USING ERRCODE = '22023';
         END IF;
         IF payload->>'location_scope' <> 'all' THEN
         RAISE EXCEPTION 'provision_organization: location_scope must be "all"' USING ERRCODE = '22023';
         END IF;
         IF payload->>'practitioner_scope' <> 'all' THEN
         RAISE EXCEPTION 'provision_organization: practitioner_scope must be "all"' USING ERRCODE = '22023';
         END IF;

         IF (jsonb_typeof(payload->'pin_hash')='null') IS DISTINCT FROM
         (jsonb_typeof(payload->'pin_salt')='null') THEN
         RAISE EXCEPTION 'provision_organization: PIN hash and salt must both be null or both be set' USING ERRCODE='22023';
         END IF;
         IF jsonb_typeof(payload->'pin_hash')<>'null' AND payload->>'pin_hash' !~ '^[0-9a-f]{64}$' THEN
         RAISE EXCEPTION 'provision_organization: pin_hash must be 64 lowercase hex characters' USING ERRCODE = '22023';
         END IF;
         IF jsonb_typeof(payload->'pin_salt')<>'null' AND payload->>'pin_salt' !~ '^[0-9a-f]{32}$' THEN
         RAISE EXCEPTION 'provision_organization: pin_salt must be 32 lowercase hex characters' USING ERRCODE = '22023';
         END IF;

         IF payload->>'activation_code_hash' !~ '^[0-9a-f]{64}$' THEN
         RAISE EXCEPTION 'provision_organization: activation_code_hash must be 64 lowercase hex characters' USING ERRCODE = '22023';
         END IF;

         IF payload->>'location_phone' !~ '^\+[1-9]\d{1,14}$' THEN
         RAISE EXCEPTION 'provision_organization: location_phone must be a non-empty E.164 number' USING ERRCODE = '22023';
         END IF;
         IF payload->>'user_phone' !~ '^\+[1-9]\d{1,14}$' THEN
         RAISE EXCEPTION 'provision_organization: user_phone must be a non-empty E.164 number' USING ERRCODE = '22023';
         END IF;

         v_specialty_id := (payload->>'specialty_id')::uuid;
         IF v_specialty_id IS NULL THEN
         SELECT id INTO v_specialty_id FROM specialty_templates
         WHERE key='general' AND org_id IS NULL ORDER BY id LIMIT 1;
         IF NOT FOUND THEN
         RETURN jsonb_build_object('ok', false, 'reason', 'template_missing');
         END IF;
         END IF;
         IF NOT EXISTS (
         SELECT 1 FROM specialty_templates
         WHERE id = v_specialty_id AND org_id IS NULL
         ) THEN
         RAISE EXCEPTION 'provision_organization: specialty_id must reference an existing system-wide specialty_templates row' USING ERRCODE = '22023';
         END IF;

         v_org_id := (payload->>'org_id')::uuid;

         IF (payload->>'location_org_id')::uuid <> v_org_id
         OR (payload->>'practitioner_org_id')::uuid <> v_org_id
         OR (payload->>'membership_org_id')::uuid <> v_org_id
         THEN
         RAISE EXCEPTION 'provision_organization: location_org_id, practitioner_org_id and membership_org_id must all equal org_id' USING ERRCODE = '22023';
         END IF;

         v_activation_code_expires_at := (payload->>'activation_code_expires_at')::timestamptz;
         IF v_activation_code_expires_at <= v_now THEN
         RAISE EXCEPTION 'provision_organization: activation_code_expires_at must be in the future' USING ERRCODE = '22023';
         END IF;

         v_org_name := payload->>'org_name';
         v_plan_tier := payload->>'plan_tier';
         v_location_id := (payload->>'location_id')::uuid;
         v_location_name := payload->>'location_name';
         v_location_address := payload->>'location_address';
         v_location_phone := payload->>'location_phone';
         v_user_full_name := payload->>'user_full_name';
         v_user_phone := payload->>'user_phone';
         v_practitioner_id := (payload->>'practitioner_id')::uuid;
         v_practitioner_title := payload->>'practitioner_title';
         v_practitioner_full_name := coalesce(payload->>'practitioner_full_name',v_user_full_name);
         v_practitioner_syndicate := nullif(btrim(payload->>'practitioner_syndicate_number'),'');
         IF char_length(btrim(v_practitioner_full_name)) NOT BETWEEN 1 AND 255
         OR (v_practitioner_syndicate IS NOT NULL AND char_length(v_practitioner_syndicate)>50) THEN
         RAISE EXCEPTION 'provision_organization: invalid practitioner details' USING ERRCODE='22023';
         END IF;
         v_practitioner_location_id := (payload->>'practitioner_location_id')::uuid;
         v_membership_id := (payload->>'membership_id')::uuid;
         v_pin_hash := payload->>'pin_hash';
         v_pin_salt := payload->>'pin_salt';
         v_activation_code_id := (payload->>'activation_code_id')::uuid;
         v_activation_code_hash := payload->>'activation_code_hash';

         INSERT INTO organizations (id, name, plan_tier, specialty, created_at)
         VALUES (v_org_id, v_org_name, v_plan_tier, coalesce(payload->>'org_specialty','general'), v_now);

         INSERT INTO locations (id, org_id, name, address, phone, is_active)
         VALUES (v_location_id, v_org_id, v_location_name, v_location_address, v_location_phone, true);

         -- The owner is a new user of the new organization, whatever other
         -- organizations know the phone (users are per organization).
         v_user_id := (payload->>'user_id')::uuid;
         INSERT INTO users (id, org_id, full_name, phone, email, is_active)
         VALUES (v_user_id, v_org_id, v_user_full_name, v_user_phone, NULL, true);

         INSERT INTO practitioners (id, org_id, user_id, full_name, specialty_id, title, is_active, syndicate_number)
         VALUES (v_practitioner_id, v_org_id,
         CASE WHEN payload ? 'practitioner_full_name' THEN NULL ELSE v_user_id END,
         v_practitioner_full_name, v_specialty_id, v_practitioner_title, true, v_practitioner_syndicate);

         INSERT INTO practitioner_locations (id, practitioner_id, location_id, is_active)
         VALUES (v_practitioner_location_id, v_practitioner_id, v_location_id, true);

         INSERT INTO memberships (
         id, user_id, org_id, role, location_scope, practitioner_scope,
         practitioner_id, pin_hash, pin_salt, is_active
         )
         VALUES (
         v_membership_id, v_user_id, v_org_id,
         'owner', 'all', 'all', NULL,
         v_pin_hash, v_pin_salt, true
         );

         INSERT INTO activation_codes (id, org_id, location_id, code_hash, expires_at, used_at, used_by_device_id, created_at)
         VALUES (v_activation_code_id, v_org_id, v_location_id, v_activation_code_hash, v_activation_code_expires_at, NULL, NULL, v_now)
         ON CONFLICT DO NOTHING;
         IF NOT FOUND THEN
         RAISE EXCEPTION 'provision_organization: activation code already exists' USING ERRCODE='CL409';
         END IF;

         -- seq is no longer computed here — omitted from every
         -- INSERT INTO audit_log below, so Postgres assigns it via
         -- the identity column's own sequence (atomic under
         -- concurrency, unlike the SELECT MAX(seq)+1 this replaces).
         INSERT INTO audit_log (id, org_id, actor_membership_id, entity, entity_id, action, before, after, at)
         VALUES (
         (payload->>'audit_organization_id')::uuid, v_org_id, v_membership_id, 'organizations', v_org_id, 'create', NULL,
         jsonb_build_object('id', v_org_id, 'name', v_org_name, 'plan_tier', v_plan_tier, 'specialty', coalesce(payload->>'org_specialty','general'), 'created_at', v_now),
         v_now
         );

         INSERT INTO audit_log (id, org_id, actor_membership_id, entity, entity_id, action, before, after, at)
         VALUES (
         (payload->>'audit_location_id')::uuid, v_org_id, v_membership_id, 'locations', v_location_id, 'create', NULL,
         jsonb_build_object(
         'id', v_location_id, 'org_id', v_org_id, 'name', v_location_name,
         'address', v_location_address, 'phone', v_location_phone, 'is_active', true
         ),
         v_now
         );

         IF v_user_is_new THEN
         INSERT INTO audit_log (id, org_id, actor_membership_id, entity, entity_id, action, before, after, at)
         VALUES (
         (payload->>'audit_user_id')::uuid, v_org_id, v_membership_id, 'users', v_user_id, 'create', NULL,
         jsonb_build_object('id', v_user_id, 'full_name', v_user_full_name, 'phone', v_user_phone, 'email', NULL, 'is_active', true),
         v_now
         );
         END IF;

         INSERT INTO audit_log (id, org_id, actor_membership_id, entity, entity_id, action, before, after, at)
         VALUES (
         (payload->>'audit_practitioner_id')::uuid, v_org_id, v_membership_id, 'practitioners', v_practitioner_id, 'create', NULL,
         jsonb_build_object(
         'id', v_practitioner_id, 'org_id', v_org_id, 'user_id', CASE WHEN payload ? 'practitioner_full_name' THEN NULL ELSE v_user_id END,
         'full_name', v_practitioner_full_name,
         'specialty_id', v_specialty_id, 'title', v_practitioner_title,
         'syndicate_number', v_practitioner_syndicate, 'is_active', true
         ),
         v_now
         );

         INSERT INTO audit_log (id, org_id, actor_membership_id, entity, entity_id, action, before, after, at)
         VALUES (
         (payload->>'audit_practitioner_location_id')::uuid, v_org_id, v_membership_id, 'practitioner_locations', v_practitioner_location_id, 'create', NULL,
         jsonb_build_object('id', v_practitioner_location_id, 'practitioner_id', v_practitioner_id, 'location_id', v_location_id, 'is_active', true),
         v_now
         );

         INSERT INTO audit_log (id, org_id, actor_membership_id, entity, entity_id, action, before, after, at)
         VALUES (
         (payload->>'audit_membership_id')::uuid, v_org_id, v_membership_id, 'memberships', v_membership_id, 'create', NULL,
         jsonb_build_object(
         'id', v_membership_id, 'user_id', v_user_id, 'org_id', v_org_id, 'role', 'owner',
         'location_scope', 'all', 'practitioner_scope', 'all', 'practitioner_id', NULL, 'is_active', true
         ),
         v_now
         );

         INSERT INTO audit_log (id, org_id, actor_membership_id, entity, entity_id, action, before, after, at)
         VALUES (
         (payload->>'audit_activation_code_id')::uuid, v_org_id, v_membership_id, 'activation_codes', v_activation_code_id, 'create', NULL,
         jsonb_build_object(
         'id', v_activation_code_id, 'org_id', v_org_id, 'location_id', v_location_id,
         'expires_at', v_activation_code_expires_at, 'used_at', NULL, 'used_by_device_id', NULL
         ),
         v_now
         );

         RETURN jsonb_build_object(
         'organization_id', v_org_id,
         'location_id', v_location_id,
         'user_id', v_user_id,
         'user_is_new', v_user_is_new,
         'practitioner_id', v_practitioner_id,
         'practitioner_location_id', v_practitioner_location_id,
         'membership_id', v_membership_id,
         'activation_code_id', v_activation_code_id
         );
         END;
         $function$
        SQL;

    public function up(): void
    {
        $this->asRls([
            'SELECT' => ['users' => ['id'], 'memberships' => ['user_id'], 'practitioners' => ['user_id']],
        ], <<<'SQL'
            DO $$
            DECLARE v_orphans bigint;
            BEGIN
                SELECT count(*) INTO v_orphans FROM users u
                WHERE NOT EXISTS (SELECT 1 FROM memberships m WHERE m.user_id = u.id)
                  AND NOT EXISTS (SELECT 1 FROM practitioners p WHERE p.user_id = u.id);
                IF v_orphans > 0 THEN
                    RAISE EXCEPTION 'users: % user(s) belong to no organization (no membership, no practitioner); nothing was changed', v_orphans
                        USING HINT = 'Remove or attach these users by hand, then run the migration again.';
                END IF;
            END
            $$;
            SQL);

        DB::unprepared(<<<'SQL'
            ALTER TABLE users ADD COLUMN org_id uuid;
            ALTER TABLE users DROP CONSTRAINT users_phone_unique;
            SQL);

        $this->asRls([
            'SELECT' => ['users' => ['id', 'org_id', 'full_name', 'phone', 'email', 'is_active'],
                'memberships' => ['user_id', 'org_id'], 'practitioners' => ['user_id', 'org_id'],
                'audit_log' => ['org_id', 'entity', 'entity_id', 'action']],
            'INSERT' => ['users' => ['id', 'org_id', 'full_name', 'phone', 'email', 'is_active']],
            'UPDATE' => ['users' => ['org_id'], 'memberships' => ['user_id'], 'practitioners' => ['user_id']],
        ], <<<'SQL'
            DO $$
            DECLARE
                r record;
                v_copy uuid;
            BEGIN
                FOR r IN
                    WITH pairs AS (
                        SELECT user_id, org_id FROM memberships
                        UNION
                        SELECT user_id, org_id FROM practitioners WHERE user_id IS NOT NULL
                    )
                    SELECT p.user_id, p.org_id, row_number() OVER (PARTITION BY p.user_id ORDER BY
                        EXISTS (SELECT 1 FROM audit_log a WHERE a.org_id = p.org_id AND a.entity = 'users'
                                AND a.entity_id = p.user_id AND a.action = 'create') DESC, p.org_id) AS n
                    FROM pairs p
                    ORDER BY p.user_id, n
                LOOP
                    IF r.n = 1 THEN
                        UPDATE users SET org_id = r.org_id WHERE id = r.user_id;
                    ELSE
                        v_copy := gen_random_uuid();
                        INSERT INTO users (id, org_id, full_name, phone, email, is_active)
                        SELECT v_copy, r.org_id, full_name, phone, email, is_active FROM users WHERE id = r.user_id;
                        UPDATE memberships SET user_id = v_copy WHERE user_id = r.user_id AND org_id = r.org_id;
                        UPDATE practitioners SET user_id = v_copy WHERE user_id = r.user_id AND org_id = r.org_id;
                    END IF;
                END LOOP;
            END
            $$;
            SQL);

        DB::unprepared(<<<'SQL'
            ALTER TABLE users ALTER COLUMN org_id SET NOT NULL;
            ALTER TABLE users ADD CONSTRAINT users_org_id_foreign FOREIGN KEY (org_id) REFERENCES organizations (id) ON DELETE RESTRICT;
            ALTER TABLE users ADD CONSTRAINT users_org_id_phone_unique UNIQUE (org_id, phone);
            ALTER TABLE users ADD CONSTRAINT users_id_org_id_unique UNIQUE (id, org_id);
            ALTER TABLE memberships DROP CONSTRAINT memberships_user_id_foreign, ADD CONSTRAINT memberships_user_id_foreign
                FOREIGN KEY (user_id, org_id) REFERENCES users (id, org_id) ON DELETE RESTRICT;
            ALTER TABLE practitioners DROP CONSTRAINT practitioners_user_id_foreign, ADD CONSTRAINT practitioners_user_id_foreign
                FOREIGN KEY (user_id, org_id) REFERENCES users (id, org_id) ON DELETE RESTRICT;

            ALTER POLICY users_scope ON users
                USING (org_id = current_org())
                WITH CHECK (org_id = current_org());

            GRANT SELECT (org_id), INSERT (org_id) ON users TO clintra_staff;
            SQL);

        FunctionDefinitionPatch::run('public.add_staff_member(jsonb)', [
            self::STAFF_BEFORE => self::STAFF_AFTER,
            self::STAFF_INSERT_BEFORE => self::STAFF_INSERT_AFTER,
        ]);
        DB::unprepared(self::PROVISION_AFTER);
    }

    public function down(): void
    {
        DB::unprepared(self::PROVISION_BEFORE);
        FunctionDefinitionPatch::run('public.add_staff_member(jsonb)', [
            self::STAFF_AFTER => self::STAFF_BEFORE,
            self::STAFF_INSERT_AFTER => self::STAFF_INSERT_BEFORE,
        ]);

        DB::unprepared(<<<'SQL'
            REVOKE SELECT (org_id), INSERT (org_id) ON users FROM clintra_staff;

            ALTER POLICY users_scope ON users
                USING (id IN (SELECT memberships.user_id FROM memberships WHERE memberships.org_id = current_org()))
                WITH CHECK (id IN (SELECT memberships.user_id FROM memberships WHERE memberships.org_id = current_org()));

            ALTER TABLE practitioners DROP CONSTRAINT practitioners_user_id_foreign, ADD CONSTRAINT practitioners_user_id_foreign
                FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE RESTRICT;
            ALTER TABLE memberships DROP CONSTRAINT memberships_user_id_foreign, ADD CONSTRAINT memberships_user_id_foreign
                FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE RESTRICT;
            ALTER TABLE users DROP CONSTRAINT users_id_org_id_unique;
            ALTER TABLE users DROP CONSTRAINT users_org_id_phone_unique;
            ALTER TABLE users DROP CONSTRAINT users_org_id_foreign;
            SQL);

        // One user per phone again: the copy an organization's audit row created is kept, else the lowest id.
        $this->asRls([
            'SELECT' => ['users' => ['id', 'phone'], 'memberships' => ['user_id'], 'practitioners' => ['user_id'],
                'audit_log' => ['org_id', 'entity', 'entity_id', 'action']],
            'UPDATE' => ['memberships' => ['user_id'], 'practitioners' => ['user_id']],
            'DELETE' => ['users'],
        ], <<<'SQL'
            DO $$
            DECLARE r record;
            BEGIN
                FOR r IN
                    SELECT u.id, k.id AS keeper FROM users u
                    JOIN LATERAL (
                        SELECT k.id FROM users k WHERE k.phone = u.phone
                        ORDER BY EXISTS (SELECT 1 FROM audit_log a WHERE a.entity = 'users' AND a.entity_id = k.id
                                         AND a.action = 'create') DESC, k.id
                        LIMIT 1
                    ) k ON true
                    WHERE k.id <> u.id
                LOOP
                    UPDATE memberships SET user_id = r.keeper WHERE user_id = r.id;
                    UPDATE practitioners SET user_id = r.keeper WHERE user_id = r.id;
                    DELETE FROM users WHERE id = r.id;
                END LOOP;
            END
            $$;
            SQL);

        DB::unprepared(<<<'SQL'
            ALTER TABLE users ADD CONSTRAINT users_phone_unique UNIQUE (phone);
            ALTER TABLE users DROP COLUMN org_id;
            SQL);
    }

    /**
     * Runs $sql as clintra_rls (BYPASSRLS) holding $privileges for this step:
     * [privilege => [table => columns]], or [table, ...] for DELETE. Only what
     * it lacks is granted, and exactly that is revoked again.
     *
     * @param  array<string, array<int|string, mixed>>  $privileges
     */
    private function asRls(array $privileges, string $sql): void
    {
        $granted = [];
        foreach ($privileges as $privilege => $tables) {
            if ($privilege === 'DELETE') {
                foreach ($tables as $table) {
                    if (! DB::selectOne("SELECT has_table_privilege('clintra_rls', ?::regclass, 'DELETE') AS ok", [$table])->ok) {
                        $granted[] = "DELETE ON {$table}";
                    }
                }

                continue;
            }
            foreach ($tables as $table => $columns) {
                $missing = array_values(array_filter($columns, fn (string $column) => ! DB::selectOne(
                    'SELECT has_column_privilege(\'clintra_rls\', ?::regclass, ?, ?) AS ok', [$table, $column, $privilege])->ok));
                if ($missing !== []) {
                    $granted[] = "{$privilege} (".implode(', ', $missing).") ON {$table}";
                }
            }
        }

        foreach ($granted as $grant) {
            DB::statement("GRANT {$grant} TO clintra_rls");
        }
        DB::unprepared("SET ROLE clintra_rls;\n{$sql}\nRESET ROLE;");
        foreach ($granted as $grant) {
            DB::statement("REVOKE {$grant} FROM clintra_rls");
        }
    }
};

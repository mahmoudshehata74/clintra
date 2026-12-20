<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * New clinics can start with identity enforced (docs/design-identity-permissions.md).
 *
 * register_device takes the device's public key and binds it in the
 * registration's own transaction; the controller has already checked the
 * request's device proof against it. An enforced clinic refuses a device
 * without one (CL426, nothing written). For an enforced clinic whose owner
 * has no account yet, the result says which device creates it: this one
 * (the device that used the clinic's earliest device code) or the first one.
 *
 * provision_organization takes identity_enforced (boolean, absent means
 * false): the organization is created enforced and the owner gets the
 * owner's permissions and no PIN.
 *
 * auth_set_first_owner_account (owner clintra_auth): on an enforced clinic,
 * the owner, from the clinic's first live key-bound device and only while
 * the owner has no password, sets username, password, PIN and this device's
 * credential in one transaction under the per-clinic lock.
 *
 * Both changed functions are written in full, before and after. No grant
 * changes: clintra_register already inserts every device column,
 * clintra_provision every organizations and memberships column, and
 * clintra_auth already holds what the new function writes.
 */
return new class extends Migration
{
    private const REGISTER_BEFORE = <<<'SQL'
        CREATE OR REPLACE FUNCTION public.register_device(payload jsonb)
         RETURNS jsonb
         LANGUAGE plpgsql
         SECURITY DEFINER
         SET search_path TO 'public', 'pg_temp'
        AS $function$
            DECLARE
                v_allowed_keys text[] := ARRAY['device_id', 'phone', 'code_hash', 'audit_device_id', 'audit_code_used_id'];
                v_unknown_keys text[];
                v_key text;

                v_device_id uuid;
                v_phone text;
                v_code_hash text;

                v_code_id uuid;
                v_code_org_id uuid;
                v_code_location_id uuid;
                v_code_expires_at timestamptz;
                v_code_used_at timestamptz;

                v_membership_id uuid;
                v_series smallint;
                v_updated_rows int;
                v_now timestamptz := now();

                v_organization jsonb;
                v_enforced_at timestamptz;
                v_locations jsonb;
                v_practitioners jsonb;
                v_memberships jsonb;
                v_users jsonb;
            BEGIN
                IF payload->>'device_id' !~* '^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$' THEN
                    RAISE EXCEPTION 'register_device: device_id must be a well-formed uuid' USING ERRCODE = '22023';
                END IF;

                IF payload->>'phone' !~ '^\+[1-9]\d{1,14}$' THEN
                    RAISE EXCEPTION 'register_device: phone must be a non-empty E.164 number' USING ERRCODE = '22023';
                END IF;

                IF payload->>'code_hash' !~ '^[0-9a-f]{64}$' THEN
                    RAISE EXCEPTION 'register_device: code_hash must be 64 lowercase hex characters' USING ERRCODE = '22023';
                END IF;

                SELECT array_agg(k) INTO v_unknown_keys
                FROM jsonb_object_keys(payload) AS k
                WHERE k <> ALL (v_allowed_keys);

                IF v_unknown_keys IS NOT NULL THEN
                    RAISE EXCEPTION 'register_device: unknown payload key(s): %', array_to_string(v_unknown_keys, ', ')
                        USING ERRCODE = '22023';
                END IF;

                FOREACH v_key IN ARRAY v_allowed_keys LOOP
                    IF NOT jsonb_exists(payload, v_key) OR jsonb_typeof(payload -> v_key) = 'null' THEN
                        RAISE EXCEPTION 'register_device: missing or null required key "%"', v_key
                            USING ERRCODE = '22023';
                    END IF;
                END LOOP;

                v_device_id := (payload->>'device_id')::uuid;
                v_phone := payload->>'phone';
                v_code_hash := payload->>'code_hash';

                SELECT id, org_id, location_id, expires_at, used_at
                INTO v_code_id, v_code_org_id, v_code_location_id, v_code_expires_at, v_code_used_at
                FROM activation_codes
                WHERE code_hash = v_code_hash AND purpose = 'device';

                IF NOT FOUND OR v_code_used_at IS NOT NULL OR v_code_expires_at <= v_now THEN
                    RAISE EXCEPTION 'register_device: registration failed';
                END IF;

                SELECT m.id INTO v_membership_id
                FROM memberships m
                JOIN users u ON u.id = m.user_id
                WHERE m.org_id = v_code_org_id
                  AND m.role = 'owner'
                  AND m.is_active = true
                  AND u.phone = v_phone
                LIMIT 1;

                IF NOT FOUND THEN
                    RAISE EXCEPTION 'register_device: registration failed';
                END IF;

                -- Match organization suspension to sync's transaction lock.
                PERFORM pg_advisory_xact_lock(hashtextextended('sync_seq:' || v_code_org_id::text, 0));
                IF EXISTS (SELECT 1 FROM organizations WHERE id = v_code_org_id AND disabled_at IS NOT NULL) THEN
                    RAISE EXCEPTION 'register_device: organization disabled' USING ERRCODE = 'CL403';
                END IF;

                UPDATE activation_codes
                SET used_at = v_now
                WHERE id = v_code_id AND used_at IS NULL;

                GET DIAGNOSTICS v_updated_rows = ROW_COUNT;
                IF v_updated_rows = 0 THEN
                    RAISE EXCEPTION 'register_device: registration failed';
                END IF;

                -- The next series at this location: max + 1 across every
                -- device ever registered there, revoked ones included, so a
                -- number is never handed out twice. Serialised per location
                -- by a transaction-scoped advisory lock, held until this
                -- transaction commits or rolls back, so two concurrent
                -- registrations at one location can never read the same max.
                -- An advisory lock rather than a row lock: locking the
                -- locations row FOR UPDATE would need UPDATE on locations,
                -- which clintra_register deliberately does not hold, and an
                -- advisory lock needs no grant at all. Two different
                -- locations whose keys collide in the hash only queue behind
                -- each other briefly; device_location_id_series_unique is the
                -- backstop that makes a wrong number impossible either way.
                PERFORM pg_advisory_xact_lock(hashtextextended('device_series:' || v_code_location_id::text, 0));

                SELECT COALESCE(MAX(series), 0) + 1 INTO v_series
                FROM device
                WHERE location_id = v_code_location_id;

                INSERT INTO device (id, org_id, location_id, membership_id, registered_at, series)
                VALUES (v_device_id, v_code_org_id, v_code_location_id, v_membership_id, v_now, v_series);

                UPDATE activation_codes
                SET used_by_device_id = v_device_id
                WHERE id = v_code_id;

                INSERT INTO audit_log (id, org_id, actor_membership_id, entity, entity_id, action, before, after, at)
                VALUES (
                    (payload->>'audit_device_id')::uuid, v_code_org_id, v_membership_id, 'device', v_device_id, 'create', NULL,
                    jsonb_build_object(
                        'id', v_device_id, 'org_id', v_code_org_id, 'location_id', v_code_location_id,
                        'membership_id', v_membership_id, 'registered_at', v_now, 'series', v_series
                    ),
                    v_now
                );

                INSERT INTO audit_log (id, org_id, actor_membership_id, entity, entity_id, action, before, after, at)
                VALUES (
                    (payload->>'audit_code_used_id')::uuid, v_code_org_id, v_membership_id, 'activation_codes', v_code_id, 'update',
                    jsonb_build_object('used_at', NULL, 'used_by_device_id', NULL),
                    jsonb_build_object('used_at', v_now, 'used_by_device_id', v_device_id),
                    v_now
                );

                SELECT jsonb_build_object('id', id, 'name', name, 'plan_tier', plan_tier, 'created_at', created_at)
                INTO v_organization
                FROM organizations WHERE id = v_code_org_id;

                SELECT identity_enforced_at INTO v_enforced_at FROM organizations WHERE id = v_code_org_id;

                SELECT COALESCE(jsonb_agg(jsonb_build_object(
                    'id', id, 'org_id', org_id, 'name', name, 'address', address, 'phone', phone, 'is_active', is_active
                )), '[]'::jsonb)
                INTO v_locations
                FROM locations WHERE org_id = v_code_org_id;

                SELECT COALESCE(jsonb_agg(jsonb_build_object(
                    'id', id, 'org_id', org_id, 'user_id', user_id, 'full_name', full_name,
                    'specialty_id', specialty_id, 'title', title, 'is_active', is_active,
                    'syndicate_number', syndicate_number, 'rev', rev
                )), '[]'::jsonb)
                INTO v_practitioners
                FROM practitioners WHERE org_id = v_code_org_id;

                SELECT COALESCE(jsonb_agg(jsonb_build_object(
                    'id', id, 'user_id', user_id, 'org_id', org_id, 'role', role,
                    'location_scope', location_scope, 'practitioner_scope', practitioner_scope,
                    'practitioner_id', practitioner_id,
                    'is_active', is_active, 'rev', rev, 'display_name', display_name
                ) || CASE WHEN v_enforced_at IS NULL THEN jsonb_build_object('pin_hash', pin_hash, 'pin_salt', pin_salt)
                          ELSE jsonb_build_object('username', username, 'permissions', to_jsonb(permissions)) || CASE WHEN role = 'owner' AND pin_hash IS NULL THEN jsonb_build_object('pin_hash', NULL, 'pin_salt', NULL) ELSE '{}'::jsonb END END), '[]'::jsonb)
                INTO v_memberships
                FROM memberships WHERE org_id = v_code_org_id;

                SELECT COALESCE(jsonb_agg(jsonb_build_object(
                    'id', u.id, 'full_name', u.full_name, 'phone', u.phone,
                    'email', u.email, 'is_active', u.is_active
                )), '[]'::jsonb)
                INTO v_users
                FROM users u
                WHERE u.id IN (SELECT user_id FROM memberships WHERE org_id = v_code_org_id);

                RETURN jsonb_build_object(
                    'device_id', v_device_id,
                    'org_id', v_code_org_id,
                    'location_id', v_code_location_id,
                    'membership_id', v_membership_id,
                    'series', v_series,
                    'organization', v_organization,
                    'locations', v_locations,
                    'practitioners', v_practitioners,
                    'memberships', v_memberships,
                    'users', v_users
                ) || CASE WHEN v_enforced_at IS NOT NULL THEN jsonb_build_object('identity_enforced_at', v_enforced_at)
                          ELSE '{}'::jsonb END;
            END;
            $function$
        SQL;

    private const REGISTER_AFTER = <<<'SQL'
        CREATE OR REPLACE FUNCTION public.register_device(payload jsonb)
         RETURNS jsonb
         LANGUAGE plpgsql
         SECURITY DEFINER
         SET search_path TO 'public', 'pg_temp'
        AS $function$
            DECLARE
                v_allowed_keys text[] := ARRAY['device_id', 'phone', 'code_hash', 'audit_device_id', 'audit_code_used_id'];
                v_unknown_keys text[];
                v_key text;

                v_device_id uuid;
                v_phone text;
                v_code_hash text;

                v_code_id uuid;
                v_code_org_id uuid;
                v_code_location_id uuid;
                v_code_expires_at timestamptz;
                v_code_used_at timestamptz;

                v_membership_id uuid;
                v_series smallint;
                v_updated_rows int;
                v_now timestamptz := now();

                v_organization jsonb;
                v_enforced_at timestamptz;
                v_locations jsonb;
                v_practitioners jsonb;
                v_memberships jsonb;
                v_users jsonb;
                v_device_key jsonb;
                v_owner_username text;
                v_owner_setup text;
            BEGIN
                IF payload->>'device_id' !~* '^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$' THEN
                    RAISE EXCEPTION 'register_device: device_id must be a well-formed uuid' USING ERRCODE = '22023';
                END IF;

                IF payload->>'phone' !~ '^\+[1-9]\d{1,14}$' THEN
                    RAISE EXCEPTION 'register_device: phone must be a non-empty E.164 number' USING ERRCODE = '22023';
                END IF;

                IF payload->>'code_hash' !~ '^[0-9a-f]{64}$' THEN
                    RAISE EXCEPTION 'register_device: code_hash must be 64 lowercase hex characters' USING ERRCODE = '22023';
                END IF;

                SELECT array_agg(k) INTO v_unknown_keys
                FROM jsonb_object_keys(payload) AS k
                WHERE k <> ALL (v_allowed_keys || ARRAY['device_public_key']);

                IF v_unknown_keys IS NOT NULL THEN
                    RAISE EXCEPTION 'register_device: unknown payload key(s): %', array_to_string(v_unknown_keys, ', ')
                        USING ERRCODE = '22023';
                END IF;

                -- The device's own key, optional: its possession was proven by the
                -- request that carries it (DeviceRegistrationController), and it is
                -- bound in this transaction, so the token never works without it.
                IF jsonb_exists(payload, 'device_public_key') THEN
                    IF jsonb_typeof(payload -> 'device_public_key') IS DISTINCT FROM 'object'
                        OR payload #>> '{device_public_key,kty}' IS DISTINCT FROM 'EC'
                        OR payload #>> '{device_public_key,crv}' IS DISTINCT FROM 'P-256'
                        OR coalesce(payload #>> '{device_public_key,x}' ~ '^[A-Za-z0-9_-]{43}$', false) = false
                        OR coalesce(payload #>> '{device_public_key,y}' ~ '^[A-Za-z0-9_-]{43}$', false) = false THEN
                        RAISE EXCEPTION 'register_device: device_public_key must be a P-256 JWK' USING ERRCODE = '22023';
                    END IF;
                    v_device_key := jsonb_build_object('kty', 'EC', 'crv', 'P-256',
                        'x', payload #>> '{device_public_key,x}', 'y', payload #>> '{device_public_key,y}');
                END IF;

                FOREACH v_key IN ARRAY v_allowed_keys LOOP
                    IF NOT jsonb_exists(payload, v_key) OR jsonb_typeof(payload -> v_key) = 'null' THEN
                        RAISE EXCEPTION 'register_device: missing or null required key "%"', v_key
                            USING ERRCODE = '22023';
                    END IF;
                END LOOP;

                v_device_id := (payload->>'device_id')::uuid;
                v_phone := payload->>'phone';
                v_code_hash := payload->>'code_hash';

                SELECT id, org_id, location_id, expires_at, used_at
                INTO v_code_id, v_code_org_id, v_code_location_id, v_code_expires_at, v_code_used_at
                FROM activation_codes
                WHERE code_hash = v_code_hash AND purpose = 'device';

                IF NOT FOUND OR v_code_used_at IS NOT NULL OR v_code_expires_at <= v_now THEN
                    RAISE EXCEPTION 'register_device: registration failed';
                END IF;

                SELECT m.id, m.username INTO v_membership_id, v_owner_username
                FROM memberships m
                JOIN users u ON u.id = m.user_id
                WHERE m.org_id = v_code_org_id
                  AND m.role = 'owner'
                  AND m.is_active = true
                  AND u.phone = v_phone
                LIMIT 1;

                IF NOT FOUND THEN
                    RAISE EXCEPTION 'register_device: registration failed';
                END IF;

                -- Match organization suspension to sync's transaction lock.
                PERFORM pg_advisory_xact_lock(hashtextextended('sync_seq:' || v_code_org_id::text, 0));
                IF EXISTS (SELECT 1 FROM organizations WHERE id = v_code_org_id AND disabled_at IS NOT NULL) THEN
                    RAISE EXCEPTION 'register_device: organization disabled' USING ERRCODE = 'CL403';
                END IF;

                -- An enforced clinic accepts only a device that binds its key now.
                -- Checked after the code and phone, so it tells nothing to a caller
                -- without them; nothing is written.
                SELECT identity_enforced_at INTO v_enforced_at FROM organizations WHERE id = v_code_org_id;
                IF v_enforced_at IS NOT NULL AND v_device_key IS NULL THEN
                    RAISE EXCEPTION 'register_device: device key required' USING ERRCODE = 'CL426';
                END IF;

                UPDATE activation_codes
                SET used_at = v_now
                WHERE id = v_code_id AND used_at IS NULL;

                GET DIAGNOSTICS v_updated_rows = ROW_COUNT;
                IF v_updated_rows = 0 THEN
                    RAISE EXCEPTION 'register_device: registration failed';
                END IF;

                -- The next series at this location: max + 1 across every
                -- device ever registered there, revoked ones included, so a
                -- number is never handed out twice. Serialised per location
                -- by a transaction-scoped advisory lock, held until this
                -- transaction commits or rolls back, so two concurrent
                -- registrations at one location can never read the same max.
                -- An advisory lock rather than a row lock: locking the
                -- locations row FOR UPDATE would need UPDATE on locations,
                -- which clintra_register deliberately does not hold, and an
                -- advisory lock needs no grant at all. Two different
                -- locations whose keys collide in the hash only queue behind
                -- each other briefly; device_location_id_series_unique is the
                -- backstop that makes a wrong number impossible either way.
                PERFORM pg_advisory_xact_lock(hashtextextended('device_series:' || v_code_location_id::text, 0));

                SELECT COALESCE(MAX(series), 0) + 1 INTO v_series
                FROM device
                WHERE location_id = v_code_location_id;

                INSERT INTO device (id, org_id, location_id, membership_id, registered_at, series, public_key, public_key_bound_at)
                VALUES (v_device_id, v_code_org_id, v_code_location_id, v_membership_id, v_now, v_series,
                        v_device_key, CASE WHEN v_device_key IS NOT NULL THEN v_now END);

                UPDATE activation_codes
                SET used_by_device_id = v_device_id
                WHERE id = v_code_id;

                INSERT INTO audit_log (id, org_id, actor_membership_id, entity, entity_id, action, before, after, at)
                VALUES (
                    (payload->>'audit_device_id')::uuid, v_code_org_id, v_membership_id, 'device', v_device_id, 'create', NULL,
                    jsonb_build_object(
                        'id', v_device_id, 'org_id', v_code_org_id, 'location_id', v_code_location_id,
                        'membership_id', v_membership_id, 'registered_at', v_now, 'series', v_series
                    ) || CASE WHEN v_device_key IS NOT NULL THEN jsonb_build_object('public_key_bound_at', v_now)
                              ELSE '{}'::jsonb END,
                    v_now
                );

                INSERT INTO audit_log (id, org_id, actor_membership_id, entity, entity_id, action, before, after, at)
                VALUES (
                    (payload->>'audit_code_used_id')::uuid, v_code_org_id, v_membership_id, 'activation_codes', v_code_id, 'update',
                    jsonb_build_object('used_at', NULL, 'used_by_device_id', NULL),
                    jsonb_build_object('used_at', v_now, 'used_by_device_id', v_device_id),
                    v_now
                );

                SELECT jsonb_build_object('id', id, 'name', name, 'plan_tier', plan_tier, 'created_at', created_at)
                INTO v_organization
                FROM organizations WHERE id = v_code_org_id;

                -- An enforced clinic whose owner has no account yet: only the device
                -- that used the clinic's earliest device code may create it
                -- (auth_set_first_owner_account); every other device waits.
                IF v_enforced_at IS NOT NULL AND v_owner_username IS NULL THEN
                    v_owner_setup := CASE WHEN v_device_id IS NOT DISTINCT FROM (
                            SELECT c.used_by_device_id FROM activation_codes c
                            WHERE c.org_id = v_code_org_id AND c.purpose = 'device' AND c.used_by_device_id IS NOT NULL
                            ORDER BY c.created_at, c.id LIMIT 1)
                        THEN 'this_device' ELSE 'first_device' END;
                END IF;

                SELECT COALESCE(jsonb_agg(jsonb_build_object(
                    'id', id, 'org_id', org_id, 'name', name, 'address', address, 'phone', phone, 'is_active', is_active
                )), '[]'::jsonb)
                INTO v_locations
                FROM locations WHERE org_id = v_code_org_id;

                SELECT COALESCE(jsonb_agg(jsonb_build_object(
                    'id', id, 'org_id', org_id, 'user_id', user_id, 'full_name', full_name,
                    'specialty_id', specialty_id, 'title', title, 'is_active', is_active,
                    'syndicate_number', syndicate_number, 'rev', rev
                )), '[]'::jsonb)
                INTO v_practitioners
                FROM practitioners WHERE org_id = v_code_org_id;

                SELECT COALESCE(jsonb_agg(jsonb_build_object(
                    'id', id, 'user_id', user_id, 'org_id', org_id, 'role', role,
                    'location_scope', location_scope, 'practitioner_scope', practitioner_scope,
                    'practitioner_id', practitioner_id,
                    'is_active', is_active, 'rev', rev, 'display_name', display_name
                ) || CASE WHEN v_enforced_at IS NULL THEN jsonb_build_object('pin_hash', pin_hash, 'pin_salt', pin_salt)
                          ELSE jsonb_build_object('username', username, 'permissions', to_jsonb(permissions)) || CASE WHEN role = 'owner' AND pin_hash IS NULL THEN jsonb_build_object('pin_hash', NULL, 'pin_salt', NULL) ELSE '{}'::jsonb END END), '[]'::jsonb)
                INTO v_memberships
                FROM memberships WHERE org_id = v_code_org_id;

                SELECT COALESCE(jsonb_agg(jsonb_build_object(
                    'id', u.id, 'full_name', u.full_name, 'phone', u.phone,
                    'email', u.email, 'is_active', u.is_active
                )), '[]'::jsonb)
                INTO v_users
                FROM users u
                WHERE u.id IN (SELECT user_id FROM memberships WHERE org_id = v_code_org_id);

                RETURN jsonb_build_object(
                    'device_id', v_device_id,
                    'org_id', v_code_org_id,
                    'location_id', v_code_location_id,
                    'membership_id', v_membership_id,
                    'series', v_series,
                    'organization', v_organization,
                    'locations', v_locations,
                    'practitioners', v_practitioners,
                    'memberships', v_memberships,
                    'users', v_users
                ) || CASE WHEN v_enforced_at IS NOT NULL THEN jsonb_build_object('identity_enforced_at', v_enforced_at)
                          ELSE '{}'::jsonb END
                  || CASE WHEN v_owner_setup IS NOT NULL THEN jsonb_build_object('owner_setup', v_owner_setup)
                          ELSE '{}'::jsonb END;
            END;
            $function$
        SQL;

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
         'pin_hash', 'pin_salt', 'owner_existing_confirmed', 'identity_enforced',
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
         v_enforced boolean;
         v_enforced_at timestamptz;
         v_permissions text[] := '{}';
         BEGIN
         SELECT array_agg(k) INTO v_unknown_keys
         FROM jsonb_object_keys(payload) AS k
         WHERE k <> ALL (v_allowed_keys);

         IF v_unknown_keys IS NOT NULL THEN
         RAISE EXCEPTION 'provision_organization: unknown payload key(s): %', array_to_string(v_unknown_keys, ', ')
         USING ERRCODE = '22023';
         END IF;

         FOREACH v_key IN ARRAY v_allowed_keys LOOP
         IF (v_key NOT IN ('org_specialty','practitioner_full_name','practitioner_syndicate_number','owner_existing_confirmed','identity_enforced')
         AND NOT jsonb_exists(payload, v_key))
         OR (v_key NOT IN ('org_specialty','practitioner_full_name','practitioner_syndicate_number','specialty_id','pin_hash','pin_salt','owner_existing_confirmed','identity_enforced')
         AND jsonb_typeof(payload -> v_key) = 'null') THEN
         RAISE EXCEPTION 'provision_organization: missing or null required key "%"', v_key
         USING ERRCODE = '22023';
         END IF;
         END LOOP;

         IF payload ? 'owner_existing_confirmed' AND jsonb_typeof(payload->'owner_existing_confirmed') <> 'boolean' THEN
         RAISE EXCEPTION 'provision_organization: owner_existing_confirmed must be boolean' USING ERRCODE='22023';
         END IF;
         IF payload ? 'identity_enforced' AND jsonb_typeof(payload->'identity_enforced') <> 'boolean' THEN
         RAISE EXCEPTION 'provision_organization: identity_enforced must be boolean' USING ERRCODE='22023';
         END IF;
         -- An enforced clinic starts with identity enforced and the owner's
         -- permissions; the owner chooses a username, password and PIN on the
         -- clinic's first device (auth_set_first_owner_account), so none is set here.
         v_enforced := coalesce((payload->>'identity_enforced')::boolean, false);
         IF v_enforced THEN
         IF jsonb_typeof(payload->'pin_hash') IS DISTINCT FROM 'null' OR jsonb_typeof(payload->'pin_salt') IS DISTINCT FROM 'null' THEN
         RAISE EXCEPTION 'provision_organization: an enforced clinic is provisioned without a PIN' USING ERRCODE='22023';
         END IF;
         v_enforced_at := v_now;
         v_permissions := ARRAY['reports.view', 'services.manage', 'invoices.edit_items', 'invoices.void', 'cash.close',
         'staff.manage', 'schedules.manage', 'clinical.view', 'patients.archive', 'messages.send'];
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

         INSERT INTO organizations (id, name, plan_tier, specialty, created_at, identity_enforced_at)
         VALUES (v_org_id, v_org_name, v_plan_tier, coalesce(payload->>'org_specialty','general'), v_now, v_enforced_at);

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
         practitioner_id, pin_hash, pin_salt, is_active, permissions
         )
         VALUES (
         v_membership_id, v_user_id, v_org_id,
         'owner', 'all', 'all', NULL,
         v_pin_hash, v_pin_salt, true, v_permissions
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
         jsonb_build_object('id', v_org_id, 'name', v_org_name, 'plan_tier', v_plan_tier, 'specialty', coalesce(payload->>'org_specialty','general'), 'created_at', v_now)
         || CASE WHEN v_enforced THEN jsonb_build_object('identity_enforced_at', v_enforced_at) ELSE '{}'::jsonb END,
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
         ) || CASE WHEN v_enforced THEN jsonb_build_object('permissions', to_jsonb(v_permissions)) ELSE '{}'::jsonb END,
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

    private const FIRST_OWNER_ACCOUNT = <<<'SQL'
        CREATE FUNCTION auth_set_first_owner_account(p jsonb) RETURNS jsonb
            LANGUAGE plpgsql SECURITY DEFINER
            SET search_path = public, pg_temp
        AS $$
        DECLARE
            v_actor uuid := current_membership();
            v_org uuid := current_org();
            v_uuid text := '^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$';
            v_key text;
            v_member record;
            v_device_id uuid;
            v_username text;
            v_rev integer;
            v_now timestamptz := now();
        BEGIN
            IF jsonb_typeof(p) IS DISTINCT FROM 'object'
                OR (SELECT array_agg(k ORDER BY k) FROM jsonb_object_keys(p) AS k) IS DISTINCT FROM ARRAY[
                    'audit_credential_id', 'audit_membership_id', 'audit_password_id', 'credential_id',
                    'credential_public_key', 'device_id', 'password_hash', 'pin_hash', 'pin_salt', 'username'
                ] THEN
                RAISE EXCEPTION 'auth_set_first_owner_account: invalid payload' USING ERRCODE = '22023';
            END IF;
            FOREACH v_key IN ARRAY ARRAY['audit_credential_id', 'audit_membership_id', 'audit_password_id', 'credential_id', 'device_id'] LOOP
                IF jsonb_typeof(p -> v_key) IS DISTINCT FROM 'string' OR coalesce(p->>v_key ~* v_uuid, false) = false THEN
                    RAISE EXCEPTION 'auth_set_first_owner_account: invalid payload' USING ERRCODE = '22023';
                END IF;
            END LOOP;
            IF jsonb_typeof(p -> 'username') IS DISTINCT FROM 'string' OR coalesce(lower(p->>'username') ~ '^[a-z0-9._-]{3,32}$', false) = false
                OR jsonb_typeof(p -> 'password_hash') IS DISTINCT FROM 'string' OR coalesce(p->>'password_hash' ~ '^\$argon2id\$', false) = false
                OR jsonb_typeof(p -> 'pin_hash') IS DISTINCT FROM 'string' OR coalesce(p->>'pin_hash' ~ '^[0-9a-f]{64}$', false) = false
                OR jsonb_typeof(p -> 'pin_salt') IS DISTINCT FROM 'string' OR coalesce(p->>'pin_salt' ~ '^[0-9a-f]{32}$', false) = false
                OR jsonb_typeof(p -> 'credential_public_key') IS DISTINCT FROM 'object'
                OR p #>> '{credential_public_key,kty}' IS DISTINCT FROM 'EC'
                OR p #>> '{credential_public_key,crv}' IS DISTINCT FROM 'P-256'
                OR coalesce(p #>> '{credential_public_key,x}' ~ '^[A-Za-z0-9_-]{43}$', false) = false
                OR coalesce(p #>> '{credential_public_key,y}' ~ '^[A-Za-z0-9_-]{43}$', false) = false THEN
                RAISE EXCEPTION 'auth_set_first_owner_account: invalid payload' USING ERRCODE = '22023';
            END IF;

            IF v_actor IS NULL OR v_org IS NULL THEN
                RAISE EXCEPTION 'auth_set_first_owner_account: unavailable' USING ERRCODE = 'CL403';
            END IF;
            -- The same per-clinic lock as set_initial_owner_pin and sync.
            PERFORM pg_advisory_xact_lock(hashtextextended('sync_seq:' || v_org::text, 0));

            SELECT id, role, is_active, permissions, display_name, rev INTO v_member
            FROM memberships WHERE id = v_actor AND org_id = v_org FOR UPDATE;
            IF v_member.id IS NULL OR v_member.role <> 'owner' OR NOT v_member.is_active
                OR NOT EXISTS (SELECT 1 FROM organizations WHERE id = v_org AND identity_enforced_at IS NOT NULL) THEN
                RAISE EXCEPTION 'auth_set_first_owner_account: unavailable' USING ERRCODE = 'CL403';
            END IF;

            -- Only the live, key-bound device that used the clinic's earliest
            -- device code: whoever registers a later device cannot claim the owner.
            v_device_id := (p->>'device_id')::uuid;
            IF v_device_id IS DISTINCT FROM (
                    SELECT c.used_by_device_id FROM activation_codes c
                    WHERE c.org_id = v_org AND c.purpose = 'device' AND c.used_by_device_id IS NOT NULL
                    ORDER BY c.created_at, c.id LIMIT 1)
                OR NOT EXISTS (SELECT 1 FROM device d WHERE d.id = v_device_id AND d.org_id = v_org
                    AND d.kind = 'clinic' AND d.revoked_at IS NULL AND d.public_key IS NOT NULL) THEN
                RAISE EXCEPTION 'auth_set_first_owner_account: unavailable' USING ERRCODE = 'CL403';
            END IF;

            -- Only once: an owner with a password signs in or recovers instead.
            IF EXISTS (SELECT 1 FROM member_passwords WHERE membership_id = v_actor) THEN
                RAISE EXCEPTION 'auth_set_first_owner_account: account exists' USING ERRCODE = 'CL409';
            END IF;

            v_username := lower(p->>'username');
            -- A username another member holds raises 23505 here, before anything
            -- else is written.
            UPDATE memberships SET username = v_username, pin_hash = p->>'pin_hash', pin_salt = p->>'pin_salt'
            WHERE id = v_actor RETURNING rev INTO v_rev;

            INSERT INTO member_passwords (membership_id, org_id, password_hash, must_change, set_at, set_by_membership_id)
            VALUES (v_actor, v_org, p->>'password_hash', false, v_now, v_actor);

            INSERT INTO member_credentials (id, org_id, membership_id, device_id, public_key, created_at)
            VALUES ((p->>'credential_id')::uuid, v_org, v_actor, v_device_id,
                    jsonb_build_object('kty', 'EC', 'crv', 'P-256',
                                       'x', p #>> '{credential_public_key,x}', 'y', p #>> '{credential_public_key,y}'),
                    v_now);

            INSERT INTO audit_log (id, org_id, actor_membership_id, entity, entity_id, action, before, after, at)
            VALUES ((p->>'audit_membership_id')::uuid, v_org, v_actor, 'memberships', v_actor, 'update',
                    jsonb_build_object('username', NULL),
                    jsonb_build_object('username', v_username, 'pin_set', true), v_now),
                   ((p->>'audit_password_id')::uuid, v_org, v_actor, 'member_passwords', v_actor, 'create', NULL,
                    jsonb_build_object('first_owner_account', true), v_now),
                   ((p->>'audit_credential_id')::uuid, v_org, v_actor, 'member_credentials', (p->>'credential_id')::uuid,
                    'create', NULL, jsonb_build_object('device_id', v_device_id), v_now);

            INSERT INTO sync_ledger (op_id, org_id, entity, entity_id, rev, actor_membership_id, device_id, applied_at, client_created_at)
            VALUES (gen_random_uuid(), v_org, 'memberships', v_actor, v_rev, v_actor, v_device_id, v_now, v_now);

            RETURN jsonb_build_object(
                'membership_id', v_actor, 'role', v_member.role, 'permissions', to_jsonb(v_member.permissions),
                'display_name', v_member.display_name, 'username', v_username,
                'pin_hash', p->>'pin_hash', 'pin_salt', p->>'pin_salt', 'rev', v_rev,
                'must_change_password', false
            );
        END;
        $$;
        SQL;

    public function up(): void
    {
        DB::unprepared(self::REGISTER_AFTER);
        DB::unprepared(self::PROVISION_AFTER);

        // migrate:fresh keeps functions, so a replay finds this one already there.
        DB::unprepared('DROP FUNCTION IF EXISTS auth_set_first_owner_account(jsonb)');
        DB::unprepared('GRANT CREATE ON SCHEMA public TO clintra_auth');
        DB::unprepared("SET ROLE clintra_auth;\n".self::FIRST_OWNER_ACCOUNT."\n"
            ."REVOKE EXECUTE ON FUNCTION auth_set_first_owner_account(jsonb) FROM PUBLIC;\n"
            ."GRANT EXECUTE ON FUNCTION auth_set_first_owner_account(jsonb) TO clintra_app;\n"
            .'RESET ROLE;');
        DB::unprepared('REVOKE CREATE ON SCHEMA public FROM clintra_auth');
    }

    public function down(): void
    {
        DB::unprepared('DROP FUNCTION auth_set_first_owner_account(jsonb)');
        DB::unprepared(self::PROVISION_BEFORE);
        DB::unprepared(self::REGISTER_BEFORE);
    }
};

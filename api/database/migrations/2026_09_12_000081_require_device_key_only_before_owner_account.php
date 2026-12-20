<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * register_device (000080) refused every enforced clinic a device without a
 * key. A clinic enforced by the rollout must keep taking an older app's
 * keyless device until every app sends a key (its key is bound at the first
 * sign-in, as before), so the refusal now applies only while the owner has
 * no account: a clinic enforced from provisioning before its owner's setup.
 * The owner's username is read again under the per-clinic lock, so a device
 * registering while the owner finishes setup sees the account.
 *
 * auth_set_first_owner_account refuses a suspended clinic under its lock
 * too, as registration does.
 *
 * Both functions are written in full, before and after. No grant changes.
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
                -- Read again under the lock: owner setup takes the same one.
                SELECT username INTO v_owner_username FROM memberships WHERE id = v_membership_id;

                -- An enforced clinic whose owner has no account yet accepts only a
                -- device that binds its key now: such a clinic was enforced from
                -- provisioning and only an app that sends a key can set it up. A
                -- clinic enforced later still takes an older app's keyless device,
                -- which binds its key at its first sign-in. Checked after the code and
                -- phone, so it tells nothing to a caller without them; nothing is written.
                SELECT identity_enforced_at INTO v_enforced_at FROM organizations WHERE id = v_code_org_id;
                IF v_enforced_at IS NOT NULL AND v_owner_username IS NULL AND v_device_key IS NULL THEN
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

    private const FIRST_OWNER_BEFORE = <<<'SQL'
        CREATE OR REPLACE FUNCTION public.auth_set_first_owner_account(p jsonb)
         RETURNS jsonb
         LANGUAGE plpgsql
         SECURITY DEFINER
         SET search_path TO 'public', 'pg_temp'
        AS $function$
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
        $function$
        SQL;

    private const FIRST_OWNER_AFTER = <<<'SQL'
        CREATE OR REPLACE FUNCTION public.auth_set_first_owner_account(p jsonb)
         RETURNS jsonb
         LANGUAGE plpgsql
         SECURITY DEFINER
         SET search_path TO 'public', 'pg_temp'
        AS $function$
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
                OR NOT EXISTS (SELECT 1 FROM organizations WHERE id = v_org AND identity_enforced_at IS NOT NULL
                    AND disabled_at IS NULL) THEN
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
        $function$
        SQL;

    public function up(): void
    {
        DB::unprepared(self::REGISTER_AFTER);
        DB::unprepared(self::FIRST_OWNER_AFTER);
    }

    public function down(): void
    {
        DB::unprepared(self::FIRST_OWNER_BEFORE);
        DB::unprepared(self::REGISTER_BEFORE);
    }
};

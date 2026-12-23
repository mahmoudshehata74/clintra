<?php

use App\Support\Migrations\FunctionDefinitionPatch;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * N-8: admin TOTP seeds are stored encrypted with PANEL_TOTP_KEY, a key the
 * database never holds. The panel sends it on every call as a bound
 * transaction setting (clintra.totp_key); pgcrypto decrypts inside the
 * definer functions, so verification stays in SQL. Seeds written before this
 * migration stay readable in clear until `panel:encrypt-totp-seeds` (run by
 * deploy.sh) encrypts them.
 *
 * Admins are now created from the panel (owner decision 2026-12-23): a
 * step-up action, with a second admin's approval once two admins are
 * enrolled, that issues a one-time enrolment link (24 h, only its SHA-256
 * stored). The new admin chooses the password and enrols TOTP on that link;
 * the creator never sees either. A pending admin (no password yet) cannot
 * sign in and does not count as an active admin.
 */
return new class extends Migration
{
    private const ACTIONS = "'admin.login','admin.logout','admin.password_change','figures.view','org.provision',".
        "'code.mint_request','code.mint_approve','device.revoke','org.disable','org.enable',".
        "'support.open','cli.provision','cli.mint','cli.revoke','cli.admin_create',".
        "'cli.org_disable','cli.org_enable','admin.log_view','practitioner.add','practitioner.deactivate','practitioner.activate'";

    private const NEW_ACTIONS = ",'admin.create','admin.create_approve','admin.enrol','cli.admin_totp_reset','cli.totp_key_rotate','cli.totp_seeds_encrypt'";

    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE platform.admin_users
                ALTER COLUMN password_hash DROP NOT NULL,
                ALTER COLUMN totp_secret DROP NOT NULL,
                ADD COLUMN totp_secret_enc bytea NULL,
                ADD COLUMN created_via text NOT NULL DEFAULT 'cli' CHECK (created_via IN ('cli','panel')),
                ADD COLUMN created_by uuid NULL REFERENCES platform.admin_users(id) ON DELETE RESTRICT,
                ADD COLUMN approved_by uuid NULL REFERENCES platform.admin_users(id) ON DELETE RESTRICT,
                ADD CONSTRAINT admin_users_one_seed CHECK (num_nonnulls(totp_secret,totp_secret_enc)<=1),
                -- A pending admin has neither a password nor a seed; an enrolled one has both.
                ADD CONSTRAINT admin_users_enrolled CHECK ((password_hash IS NULL)=(totp_secret IS NULL AND totp_secret_enc IS NULL));

            CREATE TABLE platform.admin_create_requests (
                id uuid PRIMARY KEY,
                email varchar(254) NOT NULL CHECK (email=lower(email)),
                name varchar(120) NOT NULL,
                requested_by uuid NOT NULL REFERENCES platform.admin_users(id) ON DELETE RESTRICT,
                requested_at timestamptz NOT NULL DEFAULT now(),
                expires_at timestamptz NOT NULL,
                approved_by uuid NULL REFERENCES platform.admin_users(id) ON DELETE RESTRICT,
                approved_at timestamptz NULL,
                admin_user_id uuid NULL REFERENCES platform.admin_users(id) ON DELETE RESTRICT,
                CHECK (approved_by IS NULL OR approved_by<>requested_by)
            );
            CREATE TABLE platform.admin_enrolments (
                id uuid PRIMARY KEY,
                admin_user_id uuid NOT NULL REFERENCES platform.admin_users(id) ON DELETE RESTRICT,
                token_hash text NOT NULL UNIQUE CHECK (token_hash ~ '^[0-9a-f]{64}$'),
                created_at timestamptz NOT NULL DEFAULT now(),
                expires_at timestamptz NOT NULL,
                used_at timestamptz NULL,
                failed_attempts integer NOT NULL DEFAULT 0,
                totp_secret_enc bytea NULL
            );
            CREATE INDEX admin_enrolments_admin ON platform.admin_enrolments (admin_user_id);
            REVOKE ALL ON platform.admin_create_requests, platform.admin_enrolments FROM PUBLIC, clintra_admin_app;
            GRANT SELECT, INSERT ON platform.admin_create_requests, platform.admin_enrolments TO clintra_admin_auth;
            GRANT UPDATE (approved_by, approved_at, admin_user_id) ON platform.admin_create_requests TO clintra_admin_auth;
            GRANT UPDATE (expires_at, used_at, failed_attempts, totp_secret_enc) ON platform.admin_enrolments TO clintra_admin_auth;
            GRANT INSERT (id, email, name, must_change_password, created_via, created_by, approved_by) ON platform.admin_users TO clintra_admin_auth;
            GRANT UPDATE (totp_secret, totp_secret_enc, name, created_by, approved_by, created_at) ON platform.admin_users TO clintra_admin_auth;
            GRANT INSERT ON platform.admin_recovery_codes TO clintra_admin_auth;
        SQL);

        DB::statement('ALTER TABLE platform.admin_log DROP CONSTRAINT admin_log_action_check');
        DB::statement('ALTER TABLE platform.admin_log ADD CONSTRAINT admin_log_action_check CHECK (action IN ('.self::ACTIONS.self::NEW_ACTIONS.'))');

        DB::statement('GRANT CREATE ON SCHEMA platform TO clintra_admin_auth');
        DB::statement('SET ROLE clintra_admin_auth');
        try {
            FunctionDefinitionPatch::run('platform.admin_log_write(uuid,uuid,text,uuid,uuid,boolean,text,jsonb,inet,text)', [
                "'practitioner.add','practitioner.deactivate','practitioner.activate')" => "'practitioner.add','practitioner.deactivate','practitioner.activate'".self::NEW_ACTIONS.')',
            ]);
            FunctionDefinitionPatch::run('platform.admin_log_cli(jsonb)', [
                "'cli.org_disable','cli.org_enable') OR jsonb_typeof(p->'detail')" => "'cli.org_disable','cli.org_enable','cli.admin_totp_reset','cli.totp_key_rotate') OR jsonb_typeof(p->'detail')",
            ]);
            FunctionDefinitionPatch::run('platform.admin_log_refusal(jsonb)', [
                "'support.open') THEN" => "'support.open','admin.create','admin.create_approve') THEN",
            ]);
            DB::unprepared(self::KEY_FUNCTIONS);
            FunctionDefinitionPatch::run('platform.admin_login(jsonb)', [
                'WHERE email=v_email AND is_active FOR UPDATE;' => 'WHERE email=v_email AND is_active AND password_hash IS NOT NULL FOR UPDATE;',
                'platform.totp_at(v_user.totp_secret,s)' => 'platform.totp_at(platform.totp_seed(v_user.totp_secret,v_user.totp_secret_enc),s)',
            ]);
            FunctionDefinitionPatch::run('platform.admin_step_up(uuid,text)', [
                'SELECT totp_secret,last_totp_step INTO v_secret,v_last FROM platform.admin_users' => 'SELECT platform.totp_seed(totp_secret,totp_secret_enc),last_totp_step INTO v_secret,v_last FROM platform.admin_users',
                'WHERE id=p_admin AND is_active FOR UPDATE;' => 'WHERE id=p_admin AND is_active AND password_hash IS NOT NULL FOR UPDATE;',
            ]);
            FunctionDefinitionPatch::run('platform.admin_active_count()', [
                'FROM platform.admin_users WHERE is_active' => 'FROM platform.admin_users WHERE is_active AND password_hash IS NOT NULL',
            ]);
            DB::unprepared(self::CREATION_FUNCTIONS);
            DB::unprepared(self::ENROLMENT_FUNCTIONS);
        } finally {
            DB::statement('RESET ROLE');
        }
        DB::statement('REVOKE CREATE ON SCHEMA platform FROM clintra_admin_auth');
    }

    public function down(): void
    {
        $blocked = DB::selectOne('SELECT count(*) AS n FROM platform.admin_users WHERE totp_secret_enc IS NOT NULL OR password_hash IS NULL')->n;
        if ($blocked > 0) {
            // The clear column cannot be refilled without PANEL_TOTP_KEY, and a pending admin has no password.
            throw new RuntimeException("{$blocked} admin rows hold an encrypted seed or are pending enrolment; restore a backup taken before 000087 instead of rolling back.");
        }
        DB::statement('GRANT CREATE ON SCHEMA platform TO clintra_admin_auth');
        DB::statement('SET ROLE clintra_admin_auth');
        try {
            DB::unprepared(<<<'SQL'
                DROP FUNCTION platform.admin_rotate_totp_key();
                DROP FUNCTION platform.admin_totp_key_check();
                DROP FUNCTION platform.admin_encrypt_totp_seeds();
                DROP FUNCTION platform.admin_enrolment_complete(jsonb);
                DROP FUNCTION platform.admin_enrolment_begin(jsonb);
                DROP FUNCTION platform.admin_enrolment_link_state(text);
                DROP FUNCTION platform.admin_admin_list(uuid);
                DROP FUNCTION platform.admin_approve_admin(uuid,text,uuid,text,uuid);
                DROP FUNCTION platform.admin_create_admin(uuid,text,jsonb,uuid);
                DROP FUNCTION platform.admin_create_pending(text,text,uuid,uuid,text);
                DROP FUNCTION platform.admin_email_free(text,uuid);
            SQL);
            FunctionDefinitionPatch::run('platform.admin_active_count()', [
                'FROM platform.admin_users WHERE is_active AND password_hash IS NOT NULL' => 'FROM platform.admin_users WHERE is_active',
            ]);
            FunctionDefinitionPatch::run('platform.admin_step_up(uuid,text)', [
                'SELECT platform.totp_seed(totp_secret,totp_secret_enc),last_totp_step INTO v_secret,v_last FROM platform.admin_users' => 'SELECT totp_secret,last_totp_step INTO v_secret,v_last FROM platform.admin_users',
                'WHERE id=p_admin AND is_active AND password_hash IS NOT NULL FOR UPDATE;' => 'WHERE id=p_admin AND is_active FOR UPDATE;',
            ]);
            FunctionDefinitionPatch::run('platform.admin_login(jsonb)', [
                'WHERE email=v_email AND is_active AND password_hash IS NOT NULL FOR UPDATE;' => 'WHERE email=v_email AND is_active FOR UPDATE;',
                'platform.totp_at(platform.totp_seed(v_user.totp_secret,v_user.totp_secret_enc),s)' => 'platform.totp_at(v_user.totp_secret,s)',
            ]);
            DB::unprepared(<<<'SQL'
                DROP FUNCTION platform.totp_encrypt(bytea);
                DROP FUNCTION platform.totp_seed(bytea,bytea);
                DROP FUNCTION platform.totp_key(text);
            SQL);
            FunctionDefinitionPatch::run('platform.admin_log_refusal(jsonb)', [
                "'support.open','admin.create','admin.create_approve') THEN" => "'support.open') THEN",
            ]);
            FunctionDefinitionPatch::run('platform.admin_log_cli(jsonb)', [
                "'cli.org_disable','cli.org_enable','cli.admin_totp_reset','cli.totp_key_rotate') OR jsonb_typeof(p->'detail')" => "'cli.org_disable','cli.org_enable') OR jsonb_typeof(p->'detail')",
            ]);
            FunctionDefinitionPatch::run('platform.admin_log_write(uuid,uuid,text,uuid,uuid,boolean,text,jsonb,inet,text)', [
                "'practitioner.add','practitioner.deactivate','practitioner.activate'".self::NEW_ACTIONS.')' => "'practitioner.add','practitioner.deactivate','practitioner.activate')",
            ]);
        } finally {
            DB::statement('RESET ROLE');
        }
        DB::statement('REVOKE CREATE ON SCHEMA platform FROM clintra_admin_auth');
        // admin_log is append-only: rows with the new actions stay, so the old check is not re-validated.
        DB::statement('ALTER TABLE platform.admin_log DROP CONSTRAINT admin_log_action_check');
        DB::statement('ALTER TABLE platform.admin_log ADD CONSTRAINT admin_log_action_check CHECK (action IN ('.self::ACTIONS.')) NOT VALID');
        DB::unprepared(<<<'SQL'
            REVOKE INSERT ON platform.admin_recovery_codes FROM clintra_admin_auth;
            REVOKE UPDATE (totp_secret, totp_secret_enc, name, created_by, approved_by, created_at) ON platform.admin_users FROM clintra_admin_auth;
            REVOKE INSERT (id, email, name, must_change_password, created_via, created_by, approved_by) ON platform.admin_users FROM clintra_admin_auth;
            DROP TABLE platform.admin_enrolments;
            DROP TABLE platform.admin_create_requests;
            ALTER TABLE platform.admin_users
                DROP CONSTRAINT admin_users_enrolled,
                DROP CONSTRAINT admin_users_one_seed,
                DROP COLUMN approved_by,
                DROP COLUMN created_by,
                DROP COLUMN created_via,
                DROP COLUMN totp_secret_enc,
                ALTER COLUMN totp_secret SET NOT NULL,
                ALTER COLUMN password_hash SET NOT NULL;
        SQL);
    }

    private const KEY_FUNCTIONS = <<<'SQL'
        -- The key reaches Postgres only as a bound, transaction-local setting; it is never an argument
        -- written into SQL text. p_setting names which setting (the current key or, while rotating, the next).
        CREATE FUNCTION platform.totp_key(p_setting text DEFAULT 'clintra.totp_key') RETURNS text
        LANGUAGE plpgsql STABLE SECURITY DEFINER SET search_path=public,platform,pg_temp AS $$
        DECLARE v_key text;
        BEGIN
            IF p_setting NOT IN ('clintra.totp_key','clintra.totp_key_next') THEN
                RAISE EXCEPTION 'unknown TOTP key setting' USING ERRCODE='22023';
            END IF;
            v_key:=current_setting(p_setting,true);
            IF v_key IS NULL OR v_key !~ '^[A-Za-z0-9+/]{43}=$' THEN
                RAISE EXCEPTION 'PANEL_TOTP_KEY is missing or malformed' USING ERRCODE='28000';
            END IF;
            RETURN v_key;
        END;
        $$;
        REVOKE EXECUTE ON FUNCTION platform.totp_key(text) FROM PUBLIC;

        -- Clear seeds (written before 000087) are returned as they are until they are encrypted.
        CREATE FUNCTION platform.totp_seed(p_plain bytea,p_enc bytea) RETURNS bytea
        LANGUAGE plpgsql STABLE SECURITY DEFINER SET search_path=public,platform,pg_temp AS $$
        DECLARE v_key text;
        BEGIN
            IF p_enc IS NULL THEN RETURN p_plain; END IF;
            v_key:=platform.totp_key();
            BEGIN
                RETURN platform_crypto.pgp_sym_decrypt_bytea(p_enc,v_key);
            EXCEPTION WHEN external_routine_invocation_exception THEN
                -- A wrong key is a server fault: the call aborts without a log row or a failure count.
                RAISE EXCEPTION 'PANEL_TOTP_KEY does not decrypt the stored TOTP seed' USING ERRCODE='28000';
            END;
        END;
        $$;
        REVOKE EXECUTE ON FUNCTION platform.totp_seed(bytea,bytea) FROM PUBLIC;

        CREATE FUNCTION platform.totp_encrypt(p_seed bytea) RETURNS bytea
        LANGUAGE sql VOLATILE SECURITY DEFINER SET search_path=public,platform,pg_temp AS $$
            SELECT platform_crypto.pgp_sym_encrypt_bytea(p_seed,platform.totp_key(),'cipher-algo=aes256')
        $$;
        REVOKE EXECUTE ON FUNCTION platform.totp_encrypt(bytea) FROM PUBLIC;
        -- The API CLI break-glass commands (owner connection) write encrypted seeds.
        GRANT EXECUTE ON FUNCTION platform.totp_encrypt(bytea) TO clintra_owner;

        -- deploy.sh: encrypts the clear seeds left from before 000087 with the panel's key. Idempotent.
        CREATE FUNCTION platform.admin_encrypt_totp_seeds() RETURNS integer
        LANGUAGE plpgsql SECURITY DEFINER SET search_path=public,platform,pg_temp AS $$
        DECLARE v_count integer;
        BEGIN
            PERFORM platform.totp_key();
            UPDATE platform.admin_users SET totp_secret_enc=platform.totp_encrypt(totp_secret),totp_secret=NULL
                WHERE totp_secret IS NOT NULL;
            GET DIAGNOSTICS v_count = ROW_COUNT;
            IF v_count>0 THEN
                PERFORM platform.admin_log_write(gen_random_uuid(),NULL,'cli.totp_seeds_encrypt',NULL,NULL,true,NULL,
                    jsonb_build_object('count',v_count),NULL,NULL);
            END IF;
            RETURN v_count;
        END;
        $$;
        REVOKE EXECUTE ON FUNCTION platform.admin_encrypt_totp_seeds() FROM PUBLIC;
        GRANT EXECUTE ON FUNCTION platform.admin_encrypt_totp_seeds() TO clintra_admin_app;

        -- Counts encrypted seeds the current key decrypts (deploy and recovery checks); never raises on a wrong key.
        CREATE FUNCTION platform.admin_totp_key_check() RETURNS jsonb
        LANGUAGE plpgsql SECURITY DEFINER SET search_path=public,platform,pg_temp AS $$
        DECLARE v_key text; v_enc bytea; v_total integer:=0; v_readable integer:=0; v_clear integer;
        BEGIN
            v_key:=platform.totp_key();
            FOR v_enc IN SELECT totp_secret_enc FROM platform.admin_users WHERE totp_secret_enc IS NOT NULL
                UNION ALL SELECT totp_secret_enc FROM platform.admin_enrolments
                    WHERE totp_secret_enc IS NOT NULL AND used_at IS NULL AND expires_at>now() LOOP
                v_total:=v_total+1;
                BEGIN
                    PERFORM platform_crypto.pgp_sym_decrypt_bytea(v_enc,v_key);
                    v_readable:=v_readable+1;
                EXCEPTION WHEN external_routine_invocation_exception THEN NULL;
                END;
            END LOOP;
            SELECT count(*) INTO v_clear FROM platform.admin_users WHERE totp_secret IS NOT NULL;
            RETURN jsonb_build_object('encrypted',v_total,'readable',v_readable,'clear',v_clear);
        END;
        $$;
        REVOKE EXECUTE ON FUNCTION platform.admin_totp_key_check() FROM PUBLIC;
        GRANT EXECUTE ON FUNCTION platform.admin_totp_key_check() TO clintra_admin_app;

        -- API CLI key rotation: re-encrypts every seed from clintra.totp_key to clintra.totp_key_next in one
        -- transaction; any seed the current key cannot decrypt aborts the whole rotation.
        CREATE FUNCTION platform.admin_rotate_totp_key() RETURNS integer
        LANGUAGE plpgsql SECURITY DEFINER SET search_path=public,platform,pg_temp AS $$
        DECLARE v_next text; v_count integer; v_links integer;
        BEGIN
            v_next:=platform.totp_key('clintra.totp_key_next');
            IF v_next=platform.totp_key() THEN RAISE EXCEPTION 'the next key equals the current key' USING ERRCODE='22023'; END IF;
            UPDATE platform.admin_users SET totp_secret_enc=platform_crypto.pgp_sym_encrypt_bytea(
                    platform.totp_seed(totp_secret,totp_secret_enc),v_next,'cipher-algo=aes256'),totp_secret=NULL
                WHERE totp_secret IS NOT NULL OR totp_secret_enc IS NOT NULL;
            GET DIAGNOSTICS v_count = ROW_COUNT;
            UPDATE platform.admin_enrolments SET totp_secret_enc=NULL
                WHERE totp_secret_enc IS NOT NULL AND (used_at IS NOT NULL OR expires_at<=now());
            UPDATE platform.admin_enrolments SET totp_secret_enc=platform_crypto.pgp_sym_encrypt_bytea(
                    platform.totp_seed(NULL,totp_secret_enc),v_next,'cipher-algo=aes256')
                WHERE totp_secret_enc IS NOT NULL;
            GET DIAGNOSTICS v_links = ROW_COUNT;
            RETURN v_count+v_links;
        END;
        $$;
        REVOKE EXECUTE ON FUNCTION platform.admin_rotate_totp_key() FROM PUBLIC;
        GRANT EXECUTE ON FUNCTION platform.admin_rotate_totp_key() TO clintra_owner;
        SQL;

    private const CREATION_FUNCTIONS = <<<'SQL'
        -- An email is free unless an admin row holds it, except a pending admin whose links all ended
        -- (that admin is issued a new link), or an open creation request names it.
        CREATE FUNCTION platform.admin_email_free(p_email text,p_except_request uuid DEFAULT NULL) RETURNS boolean
        LANGUAGE sql STABLE SECURITY DEFINER SET search_path=public,platform,pg_temp AS $$
            SELECT NOT EXISTS(SELECT 1 FROM platform.admin_users u WHERE u.email=p_email
                    AND NOT (u.is_active AND u.password_hash IS NULL AND NOT EXISTS(SELECT 1 FROM platform.admin_enrolments e
                        WHERE e.admin_user_id=u.id AND e.used_at IS NULL AND e.expires_at>now())))
                AND NOT EXISTS(SELECT 1 FROM platform.admin_create_requests r WHERE r.email=p_email
                    AND r.approved_at IS NULL AND r.expires_at>now() AND r.id IS DISTINCT FROM p_except_request)
        $$;
        REVOKE EXECUTE ON FUNCTION platform.admin_email_free(text,uuid) FROM PUBLIC;

        CREATE FUNCTION platform.admin_create_pending(p_email text,p_name text,p_creator uuid,p_approver uuid,p_token_hash text) RETURNS uuid
        LANGUAGE plpgsql SECURITY DEFINER SET search_path=public,platform,pg_temp AS $$
        DECLARE v_id uuid;
        BEGIN
            SELECT id INTO v_id FROM platform.admin_users WHERE email=p_email AND is_active AND password_hash IS NULL FOR UPDATE;
            IF v_id IS NULL THEN
                v_id:=gen_random_uuid();
                INSERT INTO platform.admin_users(id,email,name,must_change_password,created_via,created_by,approved_by)
                VALUES (v_id,p_email,p_name,false,'panel',p_creator,p_approver);
            ELSE
                -- A new link for a pending admin is a new creation: it is attributed and announced again.
                UPDATE platform.admin_users SET name=p_name,created_by=p_creator,approved_by=p_approver,created_at=now()
                    WHERE id=v_id;
                UPDATE platform.admin_enrolments SET expires_at=now()
                    WHERE admin_user_id=v_id AND used_at IS NULL AND expires_at>now();
            END IF;
            INSERT INTO platform.admin_enrolments(id,admin_user_id,token_hash,expires_at)
            VALUES (gen_random_uuid(),v_id,p_token_hash,now()+interval '24 hours');
            RETURN v_id;
        END;
        $$;
        REVOKE EXECUTE ON FUNCTION platform.admin_create_pending(text,text,uuid,uuid,text) FROM PUBLIC;

        -- p_payload: {request_id,email,name[,token_hash]}; token_hash only while fewer than 2 admins are enrolled.
        CREATE FUNCTION platform.admin_create_admin(p_session uuid,p_otp text,p_payload jsonb,p_log_id uuid) RETURNS jsonb
        LANGUAGE plpgsql SECURITY DEFINER SET search_path=public,platform,pg_temp AS $$
        DECLARE
            v_state jsonb := platform.admin_session_actor(p_session,p_otp,true);
            v_admin uuid := (v_state->>'admin_user_id')::uuid;
            v_reason text := v_state->>'reason';
            v_request uuid; v_email text; v_name text; v_hash text; v_count integer; v_new uuid;
            v_ip inet; v_agent text; v_result jsonb;
        BEGIN
            SELECT ip,user_agent INTO v_ip,v_agent FROM platform.admin_sessions WHERE id=p_session;
            IF v_reason IS NULL THEN
                IF p_payload IS NULL OR jsonb_typeof(p_payload)<>'object'
                    OR EXISTS(SELECT 1 FROM jsonb_object_keys(p_payload) k WHERE k NOT IN ('request_id','email','name','token_hash'))
                    OR coalesce(p_payload->>'request_id' ~* '^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$',false)=false
                    OR jsonb_typeof(p_payload->'email') IS DISTINCT FROM 'string'
                    OR jsonb_typeof(p_payload->'name') IS DISTINCT FROM 'string'
                    OR (p_payload ? 'token_hash' AND coalesce(p_payload->>'token_hash' ~ '^[0-9a-f]{64}$',false)=false) THEN
                    v_reason:='invalid_payload';
                ELSE
                    v_request:=(p_payload->>'request_id')::uuid;
                    v_email:=lower(btrim(p_payload->>'email'));
                    v_name:=btrim(p_payload->>'name');
                    v_hash:=p_payload->>'token_hash';
                    IF char_length(v_email) NOT BETWEEN 3 AND 254 OR v_email !~ '^[^@[:space:]]+@[^@[:space:]]+\.[^@[:space:]]+$'
                        OR char_length(v_name) NOT BETWEEN 1 AND 120 THEN
                        v_reason:='invalid_payload';
                    END IF;
                END IF;
            END IF;
            IF v_reason IS NULL THEN
                PERFORM pg_advisory_xact_lock(hashtextextended('admin_create',0));
                IF EXISTS(SELECT 1 FROM platform.admin_create_requests WHERE id=v_request) THEN v_reason:='unchanged';
                ELSIF v_hash IS NOT NULL AND EXISTS(SELECT 1 FROM platform.admin_enrolments WHERE token_hash=v_hash) THEN v_reason:='invalid_payload';
                ELSIF NOT platform.admin_email_free(v_email) THEN v_reason:='email_taken';
                END IF;
            END IF;
            IF v_reason IS NULL THEN
                v_count:=platform.admin_active_count();
                IF (v_count<2 AND v_hash IS NULL) OR (v_count>=2 AND v_hash IS NOT NULL) THEN
                    v_reason:='invalid_payload';
                ELSIF v_count>=2 THEN
                    INSERT INTO platform.admin_create_requests(id,email,name,requested_by,expires_at)
                    VALUES (v_request,v_email,v_name,v_admin,now()+interval '1 hour');
                    v_result:=jsonb_build_object('ok',true,'pending',true,'request_id',v_request);
                ELSE
                    v_new:=platform.admin_create_pending(v_email,v_name,v_admin,NULL,v_hash);
                    INSERT INTO platform.admin_create_requests(id,email,name,requested_by,expires_at,approved_at,admin_user_id)
                    VALUES (v_request,v_email,v_name,v_admin,now()+interval '1 hour',now(),v_new);
                    v_result:=jsonb_build_object('ok',true,'pending',false,'admin_user_id',v_new);
                END IF;
            END IF;
            PERFORM platform.admin_log_write(coalesce(p_log_id,gen_random_uuid()),v_admin,'admin.create',NULL,
                coalesce(v_new,v_request),v_reason IS NULL,v_reason,
                v_state||jsonb_build_object('email',v_email,'single_admin',coalesce(v_count<2,false)),v_ip,v_agent);
            IF v_reason IS NOT NULL THEN RETURN jsonb_build_object('ok',false,'reason',v_reason)
                || CASE WHEN coalesce((v_state->>'all_sessions_ended')::boolean,false)
                    THEN jsonb_build_object('all_sessions_ended',true) ELSE '{}'::jsonb END; END IF;
            RETURN v_result;
        END;
        $$;
        REVOKE EXECUTE ON FUNCTION platform.admin_create_admin(uuid,text,jsonb,uuid) FROM PUBLIC;
        GRANT EXECUTE ON FUNCTION platform.admin_create_admin(uuid,text,jsonb,uuid) TO clintra_admin_app;

        CREATE FUNCTION platform.admin_approve_admin(p_session uuid,p_otp text,p_request_id uuid,p_token_hash text,p_log_id uuid) RETURNS jsonb
        LANGUAGE plpgsql SECURITY DEFINER SET search_path=public,platform,pg_temp AS $$
        DECLARE
            v_state jsonb := platform.admin_session_actor(p_session,p_otp,true);
            v_admin uuid := (v_state->>'admin_user_id')::uuid;
            v_reason text := v_state->>'reason';
            v_request platform.admin_create_requests%ROWTYPE;
            v_new uuid; v_ip inet; v_agent text;
        BEGIN
            SELECT ip,user_agent INTO v_ip,v_agent FROM platform.admin_sessions WHERE id=p_session;
            IF v_reason IS NULL THEN
                IF p_request_id IS NULL OR coalesce(p_token_hash ~ '^[0-9a-f]{64}$',false)=false THEN v_reason:='invalid_payload';
                ELSE
                    PERFORM pg_advisory_xact_lock(hashtextextended('admin_create',0));
                    SELECT * INTO v_request FROM platform.admin_create_requests WHERE id=p_request_id FOR UPDATE;
                    IF NOT FOUND THEN v_reason:='not_found';
                    ELSIF v_request.approved_at IS NOT NULL THEN v_reason:='unchanged';
                    ELSIF v_request.expires_at<=now() THEN v_reason:='expired';
                    ELSIF v_request.requested_by=v_admin THEN v_reason:='same_admin';
                    ELSIF platform.admin_active_count()<2 THEN v_reason:='approval_unavailable';
                    ELSIF EXISTS(SELECT 1 FROM platform.admin_enrolments WHERE token_hash=p_token_hash) THEN v_reason:='invalid_payload';
                    ELSIF NOT platform.admin_email_free(v_request.email,p_request_id) THEN v_reason:='email_taken';
                    ELSE
                        v_new:=platform.admin_create_pending(v_request.email,v_request.name,v_request.requested_by,v_admin,p_token_hash);
                        UPDATE platform.admin_create_requests SET approved_by=v_admin,approved_at=now(),admin_user_id=v_new
                            WHERE id=p_request_id;
                    END IF;
                END IF;
            END IF;
            PERFORM platform.admin_log_write(coalesce(p_log_id,gen_random_uuid()),v_admin,'admin.create_approve',NULL,
                coalesce(v_new,p_request_id),v_reason IS NULL,v_reason,
                v_state||jsonb_build_object('email',v_request.email,'request_id',p_request_id),v_ip,v_agent);
            IF v_reason IS NOT NULL THEN RETURN jsonb_build_object('ok',false,'reason',v_reason)
                || CASE WHEN coalesce((v_state->>'all_sessions_ended')::boolean,false)
                    THEN jsonb_build_object('all_sessions_ended',true) ELSE '{}'::jsonb END; END IF;
            RETURN jsonb_build_object('ok',true,'admin_user_id',v_new,'email',v_request.email);
        END;
        $$;
        REVOKE EXECUTE ON FUNCTION platform.admin_approve_admin(uuid,text,uuid,text,uuid) FROM PUBLIC;
        GRANT EXECUTE ON FUNCTION platform.admin_approve_admin(uuid,text,uuid,text,uuid) TO clintra_admin_app;

        -- Admins, open creation requests and the creations of the last 7 days (the home page notice).
        -- Like admin_log_page, only refusals are logged.
        CREATE FUNCTION platform.admin_admin_list(p_session uuid) RETURNS jsonb
        LANGUAGE plpgsql SECURITY DEFINER SET search_path=public,platform,pg_temp AS $$
        DECLARE
            v_state jsonb := platform.admin_session_actor(p_session,NULL,false);
            v_admin uuid := (v_state->>'admin_user_id')::uuid;
            v_reason text := v_state->>'reason';
            v_ip inet; v_agent text; v_admins jsonb; v_requests jsonb; v_recent jsonb;
        BEGIN
            IF v_reason IS NOT NULL THEN
                SELECT ip,user_agent INTO v_ip,v_agent FROM platform.admin_sessions WHERE id=p_session;
                PERFORM platform.admin_log_write(gen_random_uuid(),v_admin,'figures.view',NULL,NULL,false,v_reason,
                    jsonb_build_object('operation','admins.view'),v_ip,v_agent);
                RETURN jsonb_build_object('ok',false,'reason',v_reason);
            END IF;
            SELECT coalesce(jsonb_agg(jsonb_build_object('id',u.id,'name',u.name,'email',u.email,
                    'status',CASE WHEN u.password_hash IS NULL THEN 'pending' ELSE 'active' END,
                    'created_at',u.created_at,'created_via',u.created_via,
                    'link_expires_at',(SELECT max(e.expires_at) FROM platform.admin_enrolments e
                        WHERE e.admin_user_id=u.id AND e.used_at IS NULL AND e.expires_at>now()))
                    ORDER BY u.created_at DESC,u.id),'[]'::jsonb)
                INTO v_admins FROM (SELECT * FROM platform.admin_users WHERE is_active ORDER BY created_at DESC,id LIMIT 200) u;
            SELECT coalesce(jsonb_agg(jsonb_build_object('id',r.id,'email',r.email,'name',r.name,
                    'requested_at',r.requested_at,'expires_at',r.expires_at,'requested_by_name',q.name,
                    'can_approve',r.requested_by<>v_admin) ORDER BY r.requested_at,r.id),'[]'::jsonb)
                INTO v_requests FROM platform.admin_create_requests r JOIN platform.admin_users q ON q.id=r.requested_by
                WHERE r.approved_at IS NULL AND r.expires_at>now();
            -- Inactive admins stay in the notice: deactivating a new admin must not hide its creation.
            SELECT coalesce(jsonb_agg(jsonb_build_object('id',u.id,'name',u.name,'email',u.email,
                    'created_at',u.created_at,'created_via',u.created_via,
                    'created_by_name',c.name,'approved_by_name',a.name) ORDER BY u.created_at DESC,u.id),'[]'::jsonb)
                INTO v_recent FROM (SELECT * FROM platform.admin_users WHERE created_at>now()-interval '7 days'
                    ORDER BY created_at DESC,id LIMIT 20) u
                LEFT JOIN platform.admin_users c ON c.id=u.created_by LEFT JOIN platform.admin_users a ON a.id=u.approved_by;
            RETURN jsonb_build_object('ok',true,'admins',v_admins,'requests',v_requests,'recent',v_recent,
                'active_admin_count',platform.admin_active_count());
        END;
        $$;
        REVOKE EXECUTE ON FUNCTION platform.admin_admin_list(uuid) FROM PUBLIC;
        GRANT EXECUTE ON FUNCTION platform.admin_admin_list(uuid) TO clintra_admin_app;
        SQL;

    private const ENROLMENT_FUNCTIONS = <<<'SQL'
        -- Shared checks of the two enrolment steps. Locks the link and its admin; returns the refusal or NULL.
        CREATE FUNCTION platform.admin_enrolment_link_state(p_token_hash text) RETURNS text
        LANGUAGE plpgsql SECURITY DEFINER SET search_path=public,platform,pg_temp AS $$
        DECLARE v_link platform.admin_enrolments%ROWTYPE; v_user platform.admin_users%ROWTYPE;
        BEGIN
            IF p_token_hash IS NULL OR p_token_hash !~ '^[0-9a-f]{64}$' THEN RETURN 'not_found'; END IF;
            SELECT * INTO v_link FROM platform.admin_enrolments WHERE token_hash=p_token_hash FOR UPDATE;
            IF NOT FOUND THEN RETURN 'not_found'; END IF;
            IF v_link.used_at IS NOT NULL THEN RETURN 'unchanged'; END IF;
            IF v_link.expires_at<=now() THEN RETURN 'expired'; END IF;
            SELECT * INTO v_user FROM platform.admin_users WHERE id=v_link.admin_user_id FOR UPDATE;
            IF NOT v_user.is_active THEN RETURN 'not_found'; END IF;
            IF v_user.password_hash IS NOT NULL THEN RETURN 'unchanged'; END IF;
            RETURN NULL;
        END;
        $$;
        REVOKE EXECUTE ON FUNCTION platform.admin_enrolment_link_state(text) FROM PUBLIC;

        -- p: {token_hash,ip,user_agent,log_id}. Returns the pending admin and the seed to enrol (generated
        -- once per link, stored encrypted). Only refusals are logged; 5 refused enrolment steps from one
        -- address in 15 minutes refuse further steps from it.
        CREATE FUNCTION platform.admin_enrolment_begin(p jsonb) RETURNS jsonb
        LANGUAGE plpgsql SECURITY DEFINER SET search_path=public,platform,pg_temp AS $$
        DECLARE v_ip inet; v_log uuid; v_reason text; v_link platform.admin_enrolments%ROWTYPE;
            v_user platform.admin_users%ROWTYPE; v_seed bytea;
        BEGIN
            IF p IS NULL OR jsonb_typeof(p)<>'object'
                OR NOT p ?& ARRAY['token_hash','ip','user_agent','log_id']
                OR EXISTS(SELECT 1 FROM jsonb_object_keys(p) k WHERE k NOT IN ('token_hash','ip','user_agent','log_id'))
                OR jsonb_typeof(p->'token_hash')<>'string' OR length(p->>'token_hash')>128
                OR jsonb_typeof(p->'ip') NOT IN ('string','null') OR jsonb_typeof(p->'user_agent') NOT IN ('string','null')
                OR jsonb_typeof(p->'log_id')<>'string' THEN
                RAISE EXCEPTION 'invalid enrolment payload' USING ERRCODE='22023';
            END IF;
            BEGIN v_ip:=(p->>'ip')::inet; v_log:=(p->>'log_id')::uuid;
            EXCEPTION WHEN invalid_text_representation THEN RAISE EXCEPTION 'invalid enrolment identifiers' USING ERRCODE='22023'; END;
            IF v_ip IS NOT NULL THEN
                PERFORM pg_advisory_xact_lock(hashtextextended('admin.enrol.ip:'||host(v_ip),0));
                IF (SELECT count(*) FROM platform.admin_log WHERE action='admin.enrol' AND NOT succeeded
                    AND at>now()-interval '15 minutes' AND ip=v_ip)>=5 THEN v_reason:='rate_limited'; END IF;
            END IF;
            IF v_reason IS NULL THEN v_reason:=platform.admin_enrolment_link_state(p->>'token_hash'); END IF;
            SELECT * INTO v_link FROM platform.admin_enrolments WHERE token_hash=p->>'token_hash';
            IF v_reason IS NULL THEN
                SELECT * INTO v_user FROM platform.admin_users WHERE id=v_link.admin_user_id;
                IF v_link.totp_secret_enc IS NULL THEN
                    v_seed:=platform_crypto.gen_random_bytes(20);
                    UPDATE platform.admin_enrolments SET totp_secret_enc=platform.totp_encrypt(v_seed) WHERE id=v_link.id;
                ELSE
                    v_seed:=platform.totp_seed(NULL,v_link.totp_secret_enc);
                END IF;
                RETURN jsonb_build_object('ok',true,'email',v_user.email,'name',v_user.name,
                    'secret',encode(v_seed,'hex'),'expires_at',v_link.expires_at);
            END IF;
            PERFORM platform.admin_log_write(v_log,v_link.admin_user_id,'admin.enrol',NULL,v_link.id,false,v_reason,
                jsonb_build_object('stage','begin'),v_ip,p->>'user_agent');
            RETURN jsonb_build_object('ok',false,'reason',v_reason);
        EXCEPTION WHEN unique_violation THEN
            RAISE EXCEPTION 'invalid enrolment identifiers' USING ERRCODE='22023';
        END;
        $$;
        REVOKE EXECUTE ON FUNCTION platform.admin_enrolment_begin(jsonb) FROM PUBLIC;
        GRANT EXECUTE ON FUNCTION platform.admin_enrolment_begin(jsonb) TO clintra_admin_app;

        -- p: {token_hash,password,otp,ip,user_agent,log_id}. Sets the chosen password and the enrolled seed,
        -- issues 10 recovery codes (returned once, stored as SHA-256) and uses the link up. A wrong code
        -- counts against the link: the 5th ends it.
        CREATE FUNCTION platform.admin_enrolment_complete(p jsonb) RETURNS jsonb
        LANGUAGE plpgsql SECURITY DEFINER SET search_path=public,platform,pg_temp AS $$
        DECLARE v_ip inet; v_log uuid; v_reason text; v_link platform.admin_enrolments%ROWTYPE;
            v_seed bytea; v_step bigint; v_now_step bigint:=floor(extract(epoch FROM now())/30);
            v_codes jsonb:='[]'::jsonb; v_code text; v_email text;
        BEGIN
            IF p IS NULL OR jsonb_typeof(p)<>'object'
                OR NOT p ?& ARRAY['token_hash','password','otp','ip','user_agent','log_id']
                OR EXISTS(SELECT 1 FROM jsonb_object_keys(p) k WHERE k NOT IN ('token_hash','password','otp','ip','user_agent','log_id'))
                OR jsonb_typeof(p->'token_hash')<>'string' OR length(p->>'token_hash')>128
                OR jsonb_typeof(p->'password')<>'string' OR jsonb_typeof(p->'otp')<>'string' OR length(p->>'otp')>128
                OR jsonb_typeof(p->'ip') NOT IN ('string','null') OR jsonb_typeof(p->'user_agent') NOT IN ('string','null')
                OR jsonb_typeof(p->'log_id')<>'string' THEN
                RAISE EXCEPTION 'invalid enrolment payload' USING ERRCODE='22023';
            END IF;
            BEGIN v_ip:=(p->>'ip')::inet; v_log:=(p->>'log_id')::uuid;
            EXCEPTION WHEN invalid_text_representation THEN RAISE EXCEPTION 'invalid enrolment identifiers' USING ERRCODE='22023'; END;
            IF v_ip IS NOT NULL THEN
                PERFORM pg_advisory_xact_lock(hashtextextended('admin.enrol.ip:'||host(v_ip),0));
                IF (SELECT count(*) FROM platform.admin_log WHERE action='admin.enrol' AND NOT succeeded
                    AND at>now()-interval '15 minutes' AND ip=v_ip)>=5 THEN v_reason:='rate_limited'; END IF;
            END IF;
            IF v_reason IS NULL THEN v_reason:=platform.admin_enrolment_link_state(p->>'token_hash'); END IF;
            SELECT * INTO v_link FROM platform.admin_enrolments WHERE token_hash=p->>'token_hash';
            IF v_reason IS NULL THEN
                IF octet_length(p->>'password') NOT BETWEEN 12 AND 72 OR v_link.totp_secret_enc IS NULL THEN
                    v_reason:='invalid_payload';
                ELSE
                    v_seed:=platform.totp_seed(NULL,v_link.totp_secret_enc);
                    SELECT s INTO v_step FROM generate_series(v_now_step-1,v_now_step+1) s
                        WHERE platform.totp_at(v_seed,s)=p->>'otp' ORDER BY s LIMIT 1;
                    IF v_step IS NULL THEN
                        v_reason:='step_up_failed';
                        UPDATE platform.admin_enrolments SET failed_attempts=failed_attempts+1,
                            expires_at=CASE WHEN failed_attempts+1>=5 THEN now() ELSE expires_at END
                            WHERE id=v_link.id;
                    END IF;
                END IF;
            END IF;
            IF v_reason IS NULL THEN
                UPDATE platform.admin_users SET password_hash=platform_crypto.crypt(p->>'password',platform_crypto.gen_salt('bf',12)),
                    totp_secret=NULL,totp_secret_enc=v_link.totp_secret_enc,last_totp_step=v_step,must_change_password=false
                    WHERE id=v_link.admin_user_id RETURNING email INTO v_email;
                UPDATE platform.admin_recovery_codes SET used_at=now() WHERE admin_user_id=v_link.admin_user_id AND used_at IS NULL;
                FOR i IN 1..10 LOOP
                    v_code:=encode(platform_crypto.gen_random_bytes(16),'hex');
                    INSERT INTO platform.admin_recovery_codes(id,admin_user_id,code_hash)
                    VALUES (gen_random_uuid(),v_link.admin_user_id,encode(platform_crypto.digest(v_code,'sha256'),'hex'));
                    v_codes:=v_codes||to_jsonb(v_code);
                END LOOP;
                UPDATE platform.admin_enrolments SET used_at=now(),totp_secret_enc=NULL WHERE id=v_link.id;
            END IF;
            PERFORM platform.admin_log_write(v_log,v_link.admin_user_id,'admin.enrol',NULL,v_link.id,v_reason IS NULL,v_reason,
                jsonb_build_object('stage','complete'),v_ip,p->>'user_agent');
            IF v_reason IS NOT NULL THEN RETURN jsonb_build_object('ok',false,'reason',v_reason); END IF;
            RETURN jsonb_build_object('ok',true,'email',v_email,'recovery_codes',v_codes);
        EXCEPTION WHEN unique_violation THEN
            RAISE EXCEPTION 'invalid enrolment identifiers' USING ERRCODE='22023';
        END;
        $$;
        REVOKE EXECUTE ON FUNCTION platform.admin_enrolment_complete(jsonb) FROM PUBLIC;
        GRANT EXECUTE ON FUNCTION platform.admin_enrolment_complete(jsonb) TO clintra_admin_app;
        SQL;
};

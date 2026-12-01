<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE memberships ALTER COLUMN pin_hash DROP NOT NULL;
            ALTER TABLE memberships ALTER COLUMN pin_salt DROP NOT NULL;
            ALTER TABLE memberships ADD CONSTRAINT memberships_pin_pair_check
                CHECK ((pin_hash IS NULL) = (pin_salt IS NULL));
            ALTER TABLE memberships ADD CONSTRAINT memberships_pin_owner_check
                CHECK (pin_hash IS NOT NULL OR role = 'owner');

            GRANT UPDATE (pin_hash, pin_salt) ON memberships TO clintra_auth;
            -- The function reads only columns already granted to clintra_auth in 000043.
            -- 000052 granted this exact ledger INSERT footprint; repeat it here so the
            -- function's required grant remains explicit and pinned to this migration.
            GRANT INSERT (op_id,org_id,entity,entity_id,rev,actor_membership_id,device_id,applied_at,client_created_at)
                ON sync_ledger TO clintra_auth;
            SET ROLE clintra_auth;
            CREATE OR REPLACE FUNCTION set_initial_owner_pin(p jsonb) RETURNS jsonb
            LANGUAGE plpgsql SECURITY DEFINER SET search_path=public,pg_temp AS $$
            DECLARE
                v_actor uuid := current_membership();
                v_org uuid := current_org();
                v_member record;
                v_rev integer;
                v_now timestamptz := now();
                v_uuid text := '^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$';
            BEGIN
                IF v_actor IS NULL OR v_org IS NULL THEN
                    RAISE EXCEPTION 'set_initial_owner_pin: unavailable' USING ERRCODE='CL403';
                END IF;
                PERFORM pg_advisory_xact_lock(hashtextextended('sync_seq:'||v_org::text,0));
                SELECT id,org_id,role,is_active,pin_hash,pin_salt,rev INTO v_member
                    FROM memberships WHERE id=v_actor AND org_id=v_org FOR UPDATE;
                IF v_member.id IS NULL OR v_member.role <> 'owner' OR NOT v_member.is_active THEN
                    RAISE EXCEPTION 'set_initial_owner_pin: unavailable' USING ERRCODE='CL403';
                END IF;
                IF v_member.pin_hash IS NOT NULL THEN
                    RAISE EXCEPTION 'set_initial_owner_pin: pin_already_set' USING ERRCODE='CL409';
                END IF;
                IF p IS NULL OR jsonb_typeof(p) IS DISTINCT FROM 'object'
                    OR (SELECT array_agg(k ORDER BY k) FROM jsonb_object_keys(p) k)
                        IS DISTINCT FROM ARRAY['audit_id','pin_hash','pin_salt']
                    OR jsonb_typeof(p->'pin_hash') IS DISTINCT FROM 'string'
                    OR coalesce(p->>'pin_hash' ~ '^[0-9a-f]{64}$',false)=false
                    OR jsonb_typeof(p->'pin_salt') IS DISTINCT FROM 'string'
                    OR coalesce(p->>'pin_salt' ~ '^[0-9a-f]{32}$',false)=false
                    OR jsonb_typeof(p->'audit_id') IS DISTINCT FROM 'string'
                    OR coalesce(p->>'audit_id' ~* v_uuid,false)=false THEN
                    RAISE EXCEPTION 'set_initial_owner_pin: invalid payload' USING ERRCODE='22023';
                END IF;
                UPDATE memberships SET pin_hash=p->>'pin_hash',pin_salt=p->>'pin_salt'
                    WHERE id=v_actor RETURNING rev INTO v_rev;
                INSERT INTO audit_log(id,org_id,actor_membership_id,entity,entity_id,action,before,after,at)
                VALUES((p->>'audit_id')::uuid,v_org,v_actor,'memberships',v_actor,'update',NULL,
                    jsonb_build_object('pin_set',true),v_now);
                INSERT INTO sync_ledger(op_id,org_id,entity,entity_id,rev,actor_membership_id,device_id,applied_at,client_created_at)
                VALUES(gen_random_uuid(),v_org,'memberships',v_actor,v_rev,v_actor,NULL,v_now,v_now);
                RETURN jsonb_build_object('id',v_actor,'org_id',v_org,'pin_hash',p->>'pin_hash',
                    'pin_salt',p->>'pin_salt','rev',v_rev);
            END;
            $$;
            REVOKE EXECUTE ON FUNCTION set_initial_owner_pin(jsonb) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION set_initial_owner_pin(jsonb) TO clintra_app;
            RESET ROLE;
        SQL);
        $this->setRegistrationPinMarker(true);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            LOCK TABLE memberships IN ACCESS EXCLUSIVE MODE;
            DO $$ BEGIN
                EXECUTE 'SET LOCAL ROLE clintra_auth';
                IF EXISTS (SELECT 1 FROM memberships WHERE pin_hash IS NULL OR pin_salt IS NULL) THEN
                    RAISE EXCEPTION 'rollback of 000066 requires that every membership has a PIN' USING ERRCODE='55000';
                END IF;
                EXECUTE 'RESET ROLE';
            END $$;
            ALTER TABLE memberships ALTER COLUMN pin_hash SET NOT NULL;
            ALTER TABLE memberships ALTER COLUMN pin_salt SET NOT NULL;
            SET ROLE clintra_auth;
            DROP FUNCTION set_initial_owner_pin(jsonb);
            RESET ROLE;
            REVOKE UPDATE (pin_hash,pin_salt) ON memberships FROM clintra_auth;
            ALTER TABLE memberships DROP CONSTRAINT memberships_pin_owner_check;
            ALTER TABLE memberships DROP CONSTRAINT memberships_pin_pair_check;
        SQL);
        $this->setRegistrationPinMarker(false);
    }

    private function setRegistrationPinMarker(bool $enable): void
    {
        $original = "ELSE jsonb_build_object('username', username, 'permissions', to_jsonb(permissions)) END)";
        $updated = "ELSE jsonb_build_object('username', username, 'permissions', to_jsonb(permissions)) || CASE WHEN role = 'owner' AND pin_hash IS NULL THEN jsonb_build_object('pin_hash', NULL, 'pin_salt', NULL) ELSE '{}'::jsonb END END)";
        $body = DB::selectOne("SELECT pg_get_functiondef('register_device(jsonb)'::regprocedure) AS body")->body;
        $body = str_replace($enable ? $original : $updated, $enable ? $updated : $original, $body, $count);
        if ($count !== 1) {
            throw new RuntimeException('Expected one register_device PIN projection');
        }
        DB::unprepared($body);
    }
};

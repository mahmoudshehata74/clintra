<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $this->patch(true);
    }

    public function down(): void
    {
        $this->patch(false);
    }

    private function patch(bool $enable): void
    {
        $this->patchFunction('provision_organization(jsonb)', [
            "'pin_hash', 'pin_salt'," => "'pin_hash', 'pin_salt', 'owner_existing_confirmed',",
            "('org_specialty','practitioner_full_name','practitioner_syndicate_number')" => "('org_specialty','practitioner_full_name','practitioner_syndicate_number','owner_existing_confirmed')",
            "('org_specialty','practitioner_full_name','practitioner_syndicate_number','specialty_id','pin_hash','pin_salt')" => "('org_specialty','practitioner_full_name','practitioner_syndicate_number','specialty_id','pin_hash','pin_salt','owner_existing_confirmed')",
            "v_user_is_new boolean := true;" => "v_user_is_new boolean := true;\n v_existing_owner_name text;",
            "IF payload->>'role' <> 'owner' THEN" => "IF payload ? 'owner_existing_confirmed' AND jsonb_typeof(payload->'owner_existing_confirmed') <> 'boolean' THEN\n RAISE EXCEPTION 'provision_organization: owner_existing_confirmed must be boolean' USING ERRCODE='22023';\n END IF;\n IF payload->>'role' <> 'owner' THEN",
            "SELECT id INTO v_existing_user_id FROM users WHERE phone = v_user_phone;" => "SELECT id, full_name INTO v_existing_user_id, v_existing_owner_name FROM users WHERE phone = v_user_phone;",
            "IF FOUND THEN\n v_user_id := v_existing_user_id;" => "IF FOUND THEN\n IF payload ? 'owner_existing_confirmed' AND payload->>'owner_existing_confirmed' = 'false' THEN\n RAISE EXCEPTION 'owner_phone_exists' USING ERRCODE='CL409', DETAIL=v_existing_owner_name;\n END IF;\n v_user_id := v_existing_user_id;",
            "SELECT id INTO STRICT v_user_id FROM users WHERE phone = v_user_phone;\n v_user_is_new := false;" => "SELECT id, full_name INTO STRICT v_user_id, v_existing_owner_name FROM users WHERE phone = v_user_phone;\n IF payload ? 'owner_existing_confirmed' AND payload->>'owner_existing_confirmed' = 'false' THEN\n RAISE EXCEPTION 'owner_phone_exists' USING ERRCODE='CL409', DETAIL=v_existing_owner_name;\n END IF;\n v_user_is_new := false;",
        ], $enable);

        $this->patchFunction('platform.admin_provision_organization(uuid,text,jsonb,uuid)', [
            "v_result jsonb;" => "v_result jsonb; v_conflict_message text; v_existing_owner_name text;",
            "'owner_name','owner_phone','activation_code_hash'))" => "'owner_name','owner_phone','activation_code_hash','owner_existing_confirmed'))",
            "OR jsonb_typeof(p_payload->'activation_code_hash')<>'string'" => "OR jsonb_typeof(p_payload->'activation_code_hash')<>'string'\n OR (p_payload ? 'owner_existing_confirmed' AND jsonb_typeof(p_payload->'owner_existing_confirmed')<>'boolean')",
            "'user_phone',p_payload->>'owner_phone'," => "'user_phone',p_payload->>'owner_phone',\n 'owner_existing_confirmed',coalesce((p_payload->>'owner_existing_confirmed')::boolean,false),",
            "EXCEPTION WHEN SQLSTATE 'CL409' THEN\n v_reason := 'unchanged';" => "EXCEPTION WHEN SQLSTATE 'CL409' THEN\n GET STACKED DIAGNOSTICS v_conflict_message = MESSAGE_TEXT, v_existing_owner_name = PG_EXCEPTION_DETAIL;\n v_reason := CASE WHEN v_conflict_message='owner_phone_exists' THEN 'owner_phone_exists' ELSE 'unchanged' END;",
            "RETURN jsonb_build_object('ok',false,'reason',v_reason) ||" => "RETURN jsonb_build_object('ok',false,'reason',v_reason) ||\n CASE WHEN v_reason='owner_phone_exists' THEN jsonb_build_object('name',v_existing_owner_name) ELSE '{}'::jsonb END ||",
        ], $enable);
    }

    private function patchFunction(string $signature, array $changes, bool $enable): void
    {
        $definition = DB::selectOne('SELECT pg_get_functiondef(?::regprocedure) AS body', [$signature])->body;
        $normalize = fn (string $text): string => preg_replace('/\n[ \t]+/', "\n ", $text);
        $definition = $normalize($definition);
        // Databases that applied an earlier 000067 already check existing users,
        // but do not yet have its race-safe insert conflict branch.
        $hasInsertConflictBranch = str_contains($definition, 'ON CONFLICT (phone) DO NOTHING;');
        if ($signature === 'platform.admin_provision_organization(uuid,text,jsonb,uuid)'
            && ($enable ? ! str_contains($definition, "EXCEPTION WHEN SQLSTATE 'CL409'")
                : str_contains($definition, '-- owner confirmation legacy conflict handler'))) {
            unset($changes["EXCEPTION WHEN SQLSTATE 'CL409' THEN\n v_reason := 'unchanged';"]);
            $changes['v_result := provision_organization(v_payload);'] = "BEGIN\n -- owner confirmation legacy conflict handler\n v_result := provision_organization(v_payload);\n v_reason := v_result->>'reason';\n EXCEPTION WHEN SQLSTATE 'CL409' THEN\n GET STACKED DIAGNOSTICS v_conflict_message = MESSAGE_TEXT, v_existing_owner_name = PG_EXCEPTION_DETAIL;\n v_reason := CASE WHEN v_conflict_message='owner_phone_exists' THEN 'owner_phone_exists' ELSE 'unchanged' END;\n END;\n IF v_reason IS NOT NULL THEN v_org := NULL; END IF;";
        }
        foreach ($changes as $before => $after) {
            if (! $hasInsertConflictBranch && str_starts_with($before, 'SELECT id INTO STRICT v_user_id FROM users')) {
                continue;
            }
            $count = 0;
            $definition = str_replace($normalize($enable ? $before : $after), $normalize($enable ? $after : $before), $definition, $count);
            if ($count !== 1) {
                throw new RuntimeException("{$signature} body changed at anchor: {$before} ({$count})");
            }
        }
        DB::unprepared($definition);
    }
};

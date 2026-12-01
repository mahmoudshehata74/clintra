<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const SPECIALTIES = "'general','dental','physiotherapy','dermatology','pediatrics','obgyn','ophthalmology','ent','orthopedics','internal','cardiology','other'";

    public function up(): void
    {
        DB::statement("ALTER TABLE organizations ADD COLUMN specialty text NOT NULL DEFAULT 'general'");
        DB::statement('ALTER TABLE organizations ADD CONSTRAINT organizations_specialty_check CHECK (specialty IN ('.self::SPECIALTIES.'))');

        $this->patchProvision(true);
    }

    public function down(): void
    {
        $this->patchProvision(false);
        DB::statement('ALTER TABLE organizations DROP CONSTRAINT organizations_specialty_check');
        DB::statement('ALTER TABLE organizations DROP COLUMN specialty');
    }

    private function patchProvision(bool $enable): void
    {
        $definition = DB::selectOne("SELECT pg_get_functiondef('provision_organization(jsonb)'::regprocedure) AS body")->body;
        // pg_get_functiondef normalizes PL/pgSQL indentation to one space.
        $normalize = fn (string $text): string => preg_replace('/\n[ \t]+/', "\n ", $text);
        $definition = $normalize($definition);
        $legacyPanelBody = !$enable && !str_contains($definition, "WHERE key='general' AND org_id IS NULL ORDER BY id LIMIT 1;");
        $changes = [
            "'org_id', 'org_name', 'plan_tier'," => "'org_id', 'org_name', 'plan_tier', 'org_specialty',",
            "'practitioner_id', 'practitioner_title', 'practitioner_org_id', 'specialty_id'," => "'practitioner_id', 'practitioner_title', 'practitioner_org_id', 'specialty_id',\n                    'practitioner_full_name', 'practitioner_syndicate_number',",
            "v_practitioner_title text;" => "v_practitioner_title text;\n                v_practitioner_full_name text;\n                v_practitioner_syndicate text;",
            "IF NOT jsonb_exists(payload, v_key) OR jsonb_typeof(payload -> v_key) = 'null' THEN" =>
                "IF (v_key NOT IN ('org_specialty','practitioner_full_name','practitioner_syndicate_number')\n                        AND NOT jsonb_exists(payload, v_key))\n                        OR (v_key NOT IN ('org_specialty','practitioner_full_name','practitioner_syndicate_number','specialty_id','pin_hash','pin_salt')\n                        AND jsonb_typeof(payload -> v_key) = 'null') THEN",
            "IF payload->>'pin_hash' !~ '^[0-9a-f]{64}$' THEN" =>
                "IF (jsonb_typeof(payload->'pin_hash')='null') IS DISTINCT FROM\n                    (jsonb_typeof(payload->'pin_salt')='null') THEN\n                    RAISE EXCEPTION 'provision_organization: PIN hash and salt must both be null or both be set' USING ERRCODE='22023';\n                END IF;\n                IF jsonb_typeof(payload->'pin_hash')<>'null' AND payload->>'pin_hash' !~ '^[0-9a-f]{64}$' THEN",
            "IF payload->>'pin_salt' !~ '^[0-9a-f]{32}$' THEN" =>
                "IF jsonb_typeof(payload->'pin_salt')<>'null' AND payload->>'pin_salt' !~ '^[0-9a-f]{32}$' THEN",
            "IF NOT EXISTS (\n                SELECT 1 FROM specialty_templates\n                WHERE id = (payload->>'specialty_id')::uuid AND org_id IS NULL\n            ) THEN" =>
                "v_specialty_id := (payload->>'specialty_id')::uuid;\n                IF v_specialty_id IS NULL THEN\n                    SELECT id INTO v_specialty_id FROM specialty_templates\n                    WHERE key='general' AND org_id IS NULL ORDER BY id LIMIT 1;\n                    IF NOT FOUND THEN\n                        RETURN jsonb_build_object('ok', false, 'reason', 'template_missing');\n                    END IF;\n                END IF;\n                IF NOT EXISTS (\n                    SELECT 1 FROM specialty_templates\n                    WHERE id = v_specialty_id AND org_id IS NULL\n                ) THEN",
            "v_practitioner_title := payload->>'practitioner_title';" =>
                "v_practitioner_title := payload->>'practitioner_title';\n                v_practitioner_full_name := coalesce(payload->>'practitioner_full_name',v_user_full_name);\n                v_practitioner_syndicate := nullif(btrim(payload->>'practitioner_syndicate_number'),'');\n                IF char_length(btrim(v_practitioner_full_name)) NOT BETWEEN 1 AND 255\n                    OR (v_practitioner_syndicate IS NOT NULL AND char_length(v_practitioner_syndicate)>50) THEN\n                    RAISE EXCEPTION 'provision_organization: invalid practitioner details' USING ERRCODE='22023';\n                END IF;",
            "v_specialty_id := (payload->>'specialty_id')::uuid;\n                v_practitioner_location_id :=" =>
                "v_practitioner_location_id :=",
            "INSERT INTO organizations (id, name, plan_tier, created_at)\n                VALUES (v_org_id, v_org_name, v_plan_tier, v_now);" =>
                "INSERT INTO organizations (id, name, plan_tier, specialty, created_at)\n                VALUES (v_org_id, v_org_name, v_plan_tier, coalesce(payload->>'org_specialty','general'), v_now);",
            "INSERT INTO practitioners (id, org_id, user_id, full_name, specialty_id, title, is_active)\n                VALUES (v_practitioner_id, v_org_id, v_user_id, v_user_full_name, v_specialty_id, v_practitioner_title, true);" =>
                "INSERT INTO practitioners (id, org_id, user_id, full_name, specialty_id, title, is_active, syndicate_number)\n                VALUES (v_practitioner_id, v_org_id,\n                    CASE WHEN payload ? 'practitioner_full_name' THEN NULL ELSE v_user_id END,\n                    v_practitioner_full_name, v_specialty_id, v_practitioner_title, true, v_practitioner_syndicate);",
            "'name', v_org_name, 'plan_tier', v_plan_tier, 'created_at', v_now" =>
                "'name', v_org_name, 'plan_tier', v_plan_tier, 'specialty', coalesce(payload->>'org_specialty','general'), 'created_at', v_now",
            "'specialty_id', v_specialty_id, 'title', v_practitioner_title, 'is_active', true" =>
                "'specialty_id', v_specialty_id, 'title', v_practitioner_title,\n                        'syndicate_number', v_practitioner_syndicate, 'is_active', true",
            "'user_id', v_user_id, 'full_name', v_user_full_name,\n                        'specialty_id'" =>
                "'user_id', CASE WHEN payload ? 'practitioner_full_name' THEN NULL ELSE v_user_id END,\n                        'full_name', v_practitioner_full_name,\n                        'specialty_id'",
            "VALUES (v_user_id, v_user_full_name, v_user_phone, NULL, true);" =>
                "VALUES (v_user_id, v_user_full_name, v_user_phone, NULL, true)\n                    ON CONFLICT (phone) DO NOTHING;\n                    IF NOT FOUND THEN\n                        SELECT id INTO STRICT v_user_id FROM users WHERE phone = v_user_phone;\n                        v_user_is_new := false;\n                    END IF;",
            "VALUES (v_activation_code_id, v_org_id, v_location_id, v_activation_code_hash, v_activation_code_expires_at, NULL, NULL, v_now);" =>
                "VALUES (v_activation_code_id, v_org_id, v_location_id, v_activation_code_hash, v_activation_code_expires_at, NULL, NULL, v_now)\n                ON CONFLICT DO NOTHING;\n                IF NOT FOUND THEN\n                    RAISE EXCEPTION 'provision_organization: activation code already exists' USING ERRCODE='CL409';\n                END IF;",
        ];
        foreach ($changes as $old => $new) {
            if ($legacyPanelBody && (str_starts_with($old, 'IF NOT EXISTS (') || str_starts_with($old, "v_specialty_id := (payload->>'specialty_id')::uuid;"))) {
                continue;
            }
            [$from, $to] = $enable ? [$old, $new] : [$new, $old];
            if ($legacyPanelBody && str_starts_with($old, 'IF NOT jsonb_exists(payload, v_key)')) {
                $from = str_replace(",'specialty_id','pin_hash'", ",'pin_hash'", $from);
            }
            $from = $normalize($from);
            $to = $normalize($to);
            $count = 0;
            $definition = str_replace($from, $to, $definition, $count);
            if ($count !== 1) {
                throw new RuntimeException("provision_organization body changed at anchor: {$old} ({$count})");
            }
        }
        DB::unprepared($definition);
    }
};

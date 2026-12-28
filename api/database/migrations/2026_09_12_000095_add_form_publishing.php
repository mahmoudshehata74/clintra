<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A clinic's own specialty forms (docs/design-phase-2-4.md, P6;
 * docs/schema.md's v35 additions; api/docs/rls.md's "Publishing a form").
 *
 * - `specialty_templates` and `form_definitions` gain `rev` (the shared
 *   enforce_row_rev() trigger) so their rows can be pulled like any synced
 *   row, and `specialty_templates.archived_at`: removing a form archives it.
 * - publish_form(jsonb) and archive_form(jsonb), SECURITY DEFINER, owned by
 *   clintra_forms (BYPASSRLS, so each filters on current_org() itself): the
 *   only writers of a clinic's templates and definitions. clintra_app keeps
 *   SELECT only on both tables, so a pushed write to either stays refused.
 *   Each call checks the caller is an active owner, writes its rows, an
 *   audit row, and a null-device sync_ledger row per row written, so every
 *   device of the clinic pulls them. The definition's fields are checked by
 *   the endpoint (App\Support\Forms\FormSchema) before the call.
 *
 * clintra_forms is granted CREATE on the schema for this step only and has
 * it revoked again (api/scripts/provision-feature-roles.sql).
 */
return new class extends Migration
{
    private const TABLES = ['specialty_templates', 'form_definitions'];

    public function up(): void
    {
        // Functions outlive migrate:fresh (it drops tables only): drop any left from an earlier run, as the owner.
        DB::statement('DROP FUNCTION IF EXISTS publish_form(jsonb)');
        DB::statement('DROP FUNCTION IF EXISTS archive_form(jsonb)');

        foreach (self::TABLES as $table) {
            DB::statement("ALTER TABLE {$table} ADD COLUMN rev integer NOT NULL DEFAULT 1");
            DB::statement("CREATE TRIGGER {$table}_enforce_rev BEFORE INSERT OR UPDATE ON {$table} FOR EACH ROW EXECUTE FUNCTION enforce_row_rev()");
        }
        DB::statement('ALTER TABLE specialty_templates ADD COLUMN archived_at timestamptz NULL');
        // One current version per template at most: the flip below relies on it.
        DB::statement('CREATE UNIQUE INDEX form_definitions_one_current ON form_definitions (template_id) WHERE is_current');
        DB::statement('CREATE UNIQUE INDEX form_definitions_template_version_unique ON form_definitions (template_id, version)');

        DB::unprepared(<<<'SQL'
            GRANT EXECUTE ON FUNCTION current_membership(), current_org() TO clintra_forms;
            GRANT SELECT (id, org_id, role, is_active) ON memberships TO clintra_forms;
            GRANT SELECT (id, org_id, specialty_id) ON practitioners TO clintra_forms;
            GRANT SELECT, INSERT (id, org_id, key, name, generation, default_count, gap_days, resource_type, pricing_mode,
                stall_days, unit_label, provider_label), UPDATE (name, archived_at) ON specialty_templates TO clintra_forms;
            GRANT SELECT, INSERT (id, template_id, version, schema, is_current), UPDATE (is_current) ON form_definitions TO clintra_forms;
            GRANT INSERT (id, org_id, actor_membership_id, entity, entity_id, action, before, after, at) ON audit_log TO clintra_forms;
            GRANT INSERT (op_id, org_id, entity, entity_id, rev, actor_membership_id, device_id, applied_at, client_created_at)
                ON sync_ledger TO clintra_forms;
            GRANT CREATE ON SCHEMA public TO clintra_forms;
            SET ROLE clintra_forms;

            CREATE FUNCTION publish_form(p jsonb) RETURNS jsonb
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
            DECLARE
                v_actor uuid := current_membership(); v_org uuid := current_org();
                v_uuid text := '^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$';
                v_template uuid; v_definition uuid; v_name text; v_now timestamptz := now();
                v_found record; v_version integer; v_row record; v_rows jsonb := '[]'::jsonb; v_template_row jsonb;
            BEGIN
                IF v_actor IS NULL OR v_org IS NULL OR NOT EXISTS(
                    SELECT 1 FROM memberships WHERE id = v_actor AND org_id = v_org AND role = 'owner' AND is_active
                ) THEN RETURN jsonb_build_object('ok', false, 'reason', 'not_owner'); END IF;
                IF p IS NULL OR jsonb_typeof(p) <> 'object'
                    OR NOT p ?& ARRAY['template_id', 'definition_id', 'name', 'schema', 'audit_id']
                    OR EXISTS(SELECT 1 FROM jsonb_object_keys(p) k WHERE k NOT IN ('template_id', 'definition_id', 'name', 'schema', 'audit_id'))
                    OR coalesce(p->>'template_id' ~* v_uuid, false) = false
                    OR coalesce(p->>'definition_id' ~* v_uuid, false) = false
                    OR coalesce(p->>'audit_id' ~* v_uuid, false) = false
                    OR jsonb_typeof(p->'name') <> 'string' OR length(btrim(p->>'name')) NOT BETWEEN 1 AND 80
                    OR jsonb_typeof(p->'schema') <> 'object' OR (p->'schema'->>'version') IS DISTINCT FROM '2'
                    OR jsonb_typeof(p->'schema'->'fields') <> 'array'
                    OR jsonb_array_length(p->'schema'->'fields') NOT BETWEEN 1 AND 30
                    OR octet_length((p->'schema')::text) > 65536
                THEN RETURN jsonb_build_object('ok', false, 'reason', 'invalid_payload'); END IF;
                v_template := (p->>'template_id')::uuid;
                v_definition := (p->>'definition_id')::uuid;
                v_name := btrim(p->>'name');

                PERFORM pg_advisory_xact_lock(hashtextextended('sync_seq:' || v_org::text, 0));
                IF EXISTS(SELECT 1 FROM form_definitions WHERE id = v_definition) THEN
                    RETURN jsonb_build_object('ok', false, 'reason', 'invalid_payload');
                END IF;

                -- Another clinic's or a system template is not_found, and is never locked here.
                IF EXISTS(SELECT 1 FROM specialty_templates WHERE id = v_template AND org_id IS DISTINCT FROM v_org) THEN
                    RETURN jsonb_build_object('ok', false, 'reason', 'not_found');
                END IF;
                SELECT org_id, name, archived_at INTO v_found FROM specialty_templates WHERE id = v_template AND org_id = v_org FOR UPDATE;
                IF FOUND THEN
                    IF v_found.archived_at IS NOT NULL THEN RETURN jsonb_build_object('ok', false, 'reason', 'archived'); END IF;
                    IF v_found.name IS DISTINCT FROM v_name THEN
                        UPDATE specialty_templates SET name = v_name WHERE id = v_template;
                        v_rows := v_rows || jsonb_build_array(jsonb_build_object('entity', 'specialty_templates', 'id', v_template));
                    END IF;
                ELSE
                    INSERT INTO specialty_templates (id, org_id, key, name, generation, default_count, gap_days, resource_type,
                        pricing_mode, stall_days, unit_label, provider_label)
                    VALUES (v_template, v_org, 'clinic_' || replace(v_template::text, '-', ''), v_name, 'none', NULL, NULL, NULL,
                        'per_item', NULL, 'زيارة', 'دكتور');
                    v_rows := v_rows || jsonb_build_array(jsonb_build_object('entity', 'specialty_templates', 'id', v_template));
                END IF;

                SELECT coalesce(max(version), 0) + 1 INTO v_version FROM form_definitions WHERE template_id = v_template;
                FOR v_row IN UPDATE form_definitions SET is_current = false WHERE template_id = v_template AND is_current RETURNING id LOOP
                    v_rows := v_rows || jsonb_build_array(jsonb_build_object('entity', 'form_definitions', 'id', v_row.id));
                END LOOP;
                INSERT INTO form_definitions (id, template_id, version, schema, is_current)
                VALUES (v_definition, v_template, v_version, p->'schema', true);
                v_rows := v_rows || jsonb_build_array(jsonb_build_object('entity', 'form_definitions', 'id', v_definition));

                INSERT INTO audit_log (id, org_id, actor_membership_id, entity, entity_id, action, before, after, at)
                VALUES ((p->>'audit_id')::uuid, v_org, v_actor, 'form_definitions', v_definition, 'create', NULL,
                    jsonb_build_object('template_id', v_template, 'version', v_version, 'name', v_name), v_now);

                INSERT INTO sync_ledger (op_id, org_id, entity, entity_id, rev, actor_membership_id, device_id, applied_at, client_created_at)
                SELECT gen_random_uuid(), v_org, r->>'entity', (r->>'id')::uuid,
                    CASE r->>'entity'
                        WHEN 'specialty_templates' THEN (SELECT rev FROM specialty_templates WHERE id = (r->>'id')::uuid)
                        ELSE (SELECT rev FROM form_definitions WHERE id = (r->>'id')::uuid) END,
                    v_actor, NULL, v_now, v_now
                FROM jsonb_array_elements(v_rows) r;

                SELECT to_jsonb(t) INTO v_template_row FROM specialty_templates t WHERE id = v_template;
                RETURN jsonb_build_object('ok', true, 'specialty_template', v_template_row,
                    'form_definitions', (SELECT jsonb_agg(to_jsonb(d) ORDER BY d.version) FROM form_definitions d
                        WHERE d.template_id = v_template AND d.id IN (SELECT (r->>'id')::uuid FROM jsonb_array_elements(v_rows) r)));
            END;
            $$;

            CREATE FUNCTION archive_form(p jsonb) RETURNS jsonb
            LANGUAGE plpgsql SECURITY DEFINER SET search_path = public, pg_temp AS $$
            DECLARE
                v_actor uuid := current_membership(); v_org uuid := current_org();
                v_uuid text := '^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$';
                v_template uuid; v_found record; v_now timestamptz := now(); v_rev integer;
            BEGIN
                IF v_actor IS NULL OR v_org IS NULL OR NOT EXISTS(
                    SELECT 1 FROM memberships WHERE id = v_actor AND org_id = v_org AND role = 'owner' AND is_active
                ) THEN RETURN jsonb_build_object('ok', false, 'reason', 'not_owner'); END IF;
                IF p IS NULL OR jsonb_typeof(p) <> 'object' OR NOT p ?& ARRAY['template_id', 'audit_id']
                    OR EXISTS(SELECT 1 FROM jsonb_object_keys(p) k WHERE k NOT IN ('template_id', 'audit_id'))
                    OR coalesce(p->>'template_id' ~* v_uuid, false) = false
                    OR coalesce(p->>'audit_id' ~* v_uuid, false) = false
                THEN RETURN jsonb_build_object('ok', false, 'reason', 'invalid_payload'); END IF;
                v_template := (p->>'template_id')::uuid;

                PERFORM pg_advisory_xact_lock(hashtextextended('sync_seq:' || v_org::text, 0));
                SELECT org_id, archived_at INTO v_found FROM specialty_templates WHERE id = v_template AND org_id = v_org FOR UPDATE;
                IF NOT FOUND OR v_found.archived_at IS NOT NULL THEN
                    RETURN jsonb_build_object('ok', false, 'reason', 'not_found');
                END IF;
                -- A doctor still filling it keeps it: the owner picks another form for them first.
                IF EXISTS(SELECT 1 FROM practitioners WHERE org_id = v_org AND specialty_id = v_template) THEN
                    RETURN jsonb_build_object('ok', false, 'reason', 'in_use');
                END IF;
                UPDATE specialty_templates SET archived_at = v_now WHERE id = v_template RETURNING rev INTO v_rev;
                INSERT INTO audit_log (id, org_id, actor_membership_id, entity, entity_id, action, before, after, at)
                VALUES ((p->>'audit_id')::uuid, v_org, v_actor, 'specialty_templates', v_template, 'update',
                    jsonb_build_object('archived_at', NULL), jsonb_build_object('archived_at', v_now), v_now);
                INSERT INTO sync_ledger (op_id, org_id, entity, entity_id, rev, actor_membership_id, device_id, applied_at, client_created_at)
                VALUES (gen_random_uuid(), v_org, 'specialty_templates', v_template, v_rev, v_actor, NULL, v_now, v_now);
                RETURN jsonb_build_object('ok', true, 'specialty_template', (SELECT to_jsonb(t) FROM specialty_templates t WHERE id = v_template));
            END;
            $$;

            REVOKE EXECUTE ON FUNCTION publish_form(jsonb), archive_form(jsonb) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION publish_form(jsonb), archive_form(jsonb) TO clintra_app;
            RESET ROLE;
            REVOKE CREATE ON SCHEMA public FROM clintra_forms;
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP FUNCTION IF EXISTS archive_form(jsonb);
            DROP FUNCTION IF EXISTS publish_form(jsonb);
            REVOKE INSERT (op_id, org_id, entity, entity_id, rev, actor_membership_id, device_id, applied_at, client_created_at)
                ON sync_ledger FROM clintra_forms;
            REVOKE INSERT (id, org_id, actor_membership_id, entity, entity_id, action, before, after, at) ON audit_log FROM clintra_forms;
            REVOKE ALL ON form_definitions FROM clintra_forms;
            REVOKE ALL ON specialty_templates FROM clintra_forms;
            REVOKE SELECT (id, org_id, specialty_id) ON practitioners FROM clintra_forms;
            REVOKE SELECT (id, org_id, role, is_active) ON memberships FROM clintra_forms;
            REVOKE EXECUTE ON FUNCTION current_membership(), current_org() FROM clintra_forms;
        SQL);
        // A clinic's own forms go with the columns that describe them: down() runs on a test database only.
        DB::statement('DROP INDEX IF EXISTS form_definitions_template_version_unique');
        DB::statement('DROP INDEX IF EXISTS form_definitions_one_current');
        DB::statement('ALTER TABLE specialty_templates DROP COLUMN archived_at');
        foreach (array_reverse(self::TABLES) as $table) {
            DB::statement("DROP TRIGGER IF EXISTS {$table}_enforce_rev ON {$table}");
            DB::statement("ALTER TABLE {$table} DROP COLUMN rev");
        }
    }
};

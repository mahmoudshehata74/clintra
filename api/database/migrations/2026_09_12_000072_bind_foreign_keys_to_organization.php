<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Tenant scope, second step (docs/schema.md, "Row level security"): every
 * reference stays inside one organization.
 *
 * Where a row and the row it names both carry org_id, the foreign key
 * itself carries org_id: FOREIGN KEY (parent_id, org_id) REFERENCES
 * parent (id, org_id), against a UNIQUE (id, org_id) on the parent. That
 * holds for every role, definer functions included, and needs no policy.
 *
 * Where a row has no org_id of its own (it belongs to its parent: a payment
 * to its branch, a care plan item to its plan, ...) or the parent's org_id
 * may be null (system specialty templates), the policy checks the reference
 * instead. Parents whose own policy is narrower than the organization are
 * checked through clintra_rls helpers, so a row never disappears for a
 * member scoped to some branches or doctors.
 *
 * visits.care_plan_item_id gains the foreign key it never had.
 *
 * Refuses to run, changing nothing, while rows that break any of these
 * already exist (counted as clintra_rls, which bypasses row level security).
 */
return new class extends Migration
{
    /** [table, column, referenced table, constraint name]: both tables carry org_id. */
    private const COMPOSITE = [
        ['activation_codes', 'created_by_membership_id', 'memberships', 'activation_codes_created_by_membership_id_fkey'],
        ['activation_codes', 'location_id', 'locations', 'activation_codes_location_id_foreign'],
        ['activation_codes', 'used_by_device_id', 'device', 'activation_codes_used_by_device_id_foreign'],
        ['audit_log', 'actor_membership_id', 'memberships', 'audit_log_actor_membership_id_foreign'],
        ['care_plans', 'location_id', 'locations', 'care_plans_location_id_foreign'],
        ['care_plans', 'patient_id', 'patients', 'care_plans_patient_id_foreign'],
        ['care_plans', 'practitioner_id', 'practitioners', 'care_plans_practitioner_id_foreign'],
        ['device', 'location_id', 'locations', 'device_location_id_foreign'],
        ['device', 'membership_id', 'memberships', 'device_membership_id_foreign'],
        ['device', 'support_code_id', 'activation_codes', 'device_support_code_id_fkey'],
        ['device_audit_log', 'actor_membership_id', 'memberships', 'device_audit_log_actor_membership_id_fkey'],
        ['device_audit_log', 'credential_id', 'member_credentials', 'device_audit_log_credential_id_fkey'],
        ['device_audit_log', 'device_id', 'device', 'device_audit_log_device_id_fkey'],
        ['device_audit_log', 'location_id', 'locations', 'device_audit_log_location_id_fkey'],
        ['device_audit_log', 'practitioner_id', 'practitioners', 'device_audit_log_practitioner_id_fkey'],
        ['device_audit_log', 'pushed_by_membership_id', 'memberships', 'device_audit_log_pushed_by_membership_id_fkey'],
        ['invoices', 'location_id', 'locations', 'invoices_location_id_foreign'],
        ['invoices', 'patient_id', 'patients', 'invoices_patient_id_foreign'],
        ['invoices', 'practitioner_id', 'practitioners', 'invoices_practitioner_id_foreign'],
        ['invoices', 'visit_id', 'visits', 'invoices_visit_id_foreign'],
        ['login_attempts', 'device_id', 'device', 'login_attempts_device_id_fkey'],
        ['login_attempts', 'membership_id', 'memberships', 'login_attempts_membership_id_fkey'],
        ['member_credentials', 'device_id', 'device', 'member_credentials_device_id_fkey'],
        ['member_credentials', 'membership_id', 'memberships', 'member_credentials_membership_id_fkey'],
        ['member_credentials', 'revoked_by_membership_id', 'memberships', 'member_credentials_revoked_by_membership_id_fkey'],
        ['member_passwords', 'membership_id', 'memberships', 'member_passwords_membership_id_fkey'],
        ['member_passwords', 'set_by_membership_id', 'memberships', 'member_passwords_set_by_membership_id_fkey'],
        ['memberships', 'practitioner_id', 'practitioners', 'memberships_practitioner_id_foreign'],
        ['message_templates', 'updated_by', 'memberships', 'message_templates_updated_by_foreign'],
        ['messages', 'created_by', 'memberships', 'messages_created_by_foreign'],
        ['messages', 'location_id', 'locations', 'messages_location_id_foreign'],
        ['messages', 'patient_id', 'patients', 'messages_patient_id_foreign'],
        ['messages', 'visit_id', 'visits', 'messages_visit_id_foreign'],
        ['prescriptions', 'created_by', 'memberships', 'prescriptions_created_by_foreign'],
        ['prescriptions', 'location_id', 'locations', 'prescriptions_location_id_foreign'],
        ['prescriptions', 'patient_id', 'patients', 'prescriptions_patient_id_foreign'],
        ['prescriptions', 'practitioner_id', 'practitioners', 'prescriptions_practitioner_id_foreign'],
        ['prescriptions', 'visit_id', 'visits', 'prescriptions_visit_id_foreign'],
        ['sync_ledger', 'actor_membership_id', 'memberships', 'sync_ledger_actor_membership_id_fkey'],
        ['sync_ledger', 'credential_id', 'member_credentials', 'sync_ledger_credential_id_fkey'],
        ['sync_ledger', 'device_id', 'device', 'sync_ledger_device_id_fkey'],
        ['visit_form_revisions', 'corrected_by', 'memberships', 'visit_form_revisions_corrected_by_fkey'],
        ['visit_form_revisions', 'device_id', 'device', 'visit_form_revisions_device_id_fkey'],
        ['visit_form_revisions', 'visit_id', 'visits', 'visit_form_revisions_visit_id_fkey'],
        ['visits', 'created_by', 'memberships', 'visits_created_by_foreign'],
        ['visits', 'location_id', 'locations', 'visits_location_id_foreign'],
        ['visits', 'patient_id', 'patients', 'visits_patient_id_foreign'],
        ['visits', 'practitioner_id', 'practitioners', 'visits_practitioner_id_foreign'],
        ['visits', 'rescheduled_from', 'visits', 'visits_rescheduled_from_foreign'],
        ['visits', 'service_id', 'services', 'visits_service_id_foreign'],
    ];

    /**
     * Rows a policy term below would hide, or the new visits key would
     * refuse: name => [query counting them, [table => columns it reads]].
     */
    private const POLICY_CHECKS = [
        'care_plan_items.service_id' => [
            'SELECT count(*) FROM care_plan_items i JOIN care_plans c ON c.id = i.care_plan_id
                JOIN services s ON s.id = i.service_id WHERE s.org_id <> c.org_id',
            ['care_plan_items' => ['care_plan_id', 'service_id'], 'care_plans' => ['id', 'org_id'], 'services' => ['id', 'org_id']],
        ],
        'care_plan_items.visit_id' => [
            'SELECT count(*) FROM care_plan_items i JOIN care_plans c ON c.id = i.care_plan_id
                JOIN visits v ON v.id = i.visit_id WHERE v.org_id <> c.org_id',
            ['care_plan_items' => ['care_plan_id', 'visit_id'], 'care_plans' => ['id', 'org_id'], 'visits' => ['id', 'org_id']],
        ],
        'care_plan_items.depends_on_item_id' => [
            'SELECT count(*) FROM care_plan_items i JOIN care_plans c ON c.id = i.care_plan_id
                JOIN care_plan_items d ON d.id = i.depends_on_item_id JOIN care_plans dc ON dc.id = d.care_plan_id
                WHERE dc.org_id <> c.org_id',
            ['care_plan_items' => ['id', 'care_plan_id', 'depends_on_item_id'], 'care_plans' => ['id', 'org_id']],
        ],
        'care_plans.template_id' => [
            'SELECT count(*) FROM care_plans c JOIN specialty_templates t ON t.id = c.template_id
                WHERE t.org_id IS NOT NULL AND t.org_id <> c.org_id',
            ['care_plans' => ['org_id', 'template_id'], 'specialty_templates' => ['id', 'org_id']],
        ],
        'cash_close.closed_by' => [
            'SELECT count(*) FROM cash_close x JOIN locations l ON l.id = x.location_id
                JOIN memberships m ON m.id = x.closed_by WHERE m.org_id <> l.org_id',
            ['cash_close' => ['location_id', 'closed_by'], 'locations' => ['id', 'org_id'], 'memberships' => ['id', 'org_id']],
        ],
        'invoice_items.service_id' => [
            'SELECT count(*) FROM invoice_items x JOIN invoices i ON i.id = x.invoice_id
                JOIN services s ON s.id = x.service_id WHERE s.org_id <> i.org_id',
            ['invoice_items' => ['invoice_id', 'service_id'], 'invoices' => ['id', 'org_id'], 'services' => ['id', 'org_id']],
        ],
        'payments.invoice_id' => [
            'SELECT count(*) FROM payments x JOIN locations l ON l.id = x.location_id
                JOIN invoices i ON i.id = x.invoice_id WHERE i.org_id <> l.org_id',
            ['payments' => ['location_id', 'invoice_id'], 'locations' => ['id', 'org_id'], 'invoices' => ['id', 'org_id']],
        ],
        'payments.created_by' => [
            'SELECT count(*) FROM payments x JOIN locations l ON l.id = x.location_id
                JOIN memberships m ON m.id = x.created_by WHERE m.org_id <> l.org_id',
            ['payments' => ['location_id', 'created_by'], 'locations' => ['id', 'org_id'], 'memberships' => ['id', 'org_id']],
        ],
        'practitioners.specialty_id' => [
            'SELECT count(*) FROM practitioners p JOIN specialty_templates t ON t.id = p.specialty_id
                WHERE t.org_id IS NOT NULL AND t.org_id <> p.org_id',
            ['practitioners' => ['org_id', 'specialty_id'], 'specialty_templates' => ['id', 'org_id']],
        ],
        'schedules.location_id' => [
            'SELECT count(*) FROM schedules x JOIN practitioners p ON p.id = x.practitioner_id
                JOIN locations l ON l.id = x.location_id WHERE l.org_id <> p.org_id',
            ['schedules' => ['practitioner_id', 'location_id'], 'practitioners' => ['id', 'org_id'], 'locations' => ['id', 'org_id']],
        ],
        'service_price_overrides.practitioner_id' => [
            'SELECT count(*) FROM service_price_overrides x JOIN services s ON s.id = x.service_id
                JOIN practitioners p ON p.id = x.practitioner_id WHERE p.org_id <> s.org_id',
            ['service_price_overrides' => ['service_id', 'practitioner_id'], 'services' => ['id', 'org_id'], 'practitioners' => ['id', 'org_id']],
        ],
        'service_price_overrides.location_id' => [
            'SELECT count(*) FROM service_price_overrides x JOIN services s ON s.id = x.service_id
                JOIN locations l ON l.id = x.location_id WHERE l.org_id <> s.org_id',
            ['service_price_overrides' => ['service_id', 'location_id'], 'services' => ['id', 'org_id'], 'locations' => ['id', 'org_id']],
        ],
        'visit_form_data.form_definition_id' => [
            'SELECT count(*) FROM visit_form_data x JOIN visits v ON v.id = x.visit_id
                JOIN form_definitions f ON f.id = x.form_definition_id JOIN specialty_templates t ON t.id = f.template_id
                WHERE t.org_id IS NOT NULL AND t.org_id <> v.org_id',
            ['visit_form_data' => ['visit_id', 'form_definition_id'], 'visits' => ['id', 'org_id'],
                'form_definitions' => ['id', 'template_id'], 'specialty_templates' => ['id', 'org_id']],
        ],
        'visits.care_plan_item_id' => [
            'SELECT count(*) FROM visits v LEFT JOIN care_plan_items i ON i.id = v.care_plan_item_id
                LEFT JOIN care_plans c ON c.id = i.care_plan_id
                WHERE v.care_plan_item_id IS NOT NULL AND (i.id IS NULL OR c.org_id <> v.org_id)',
            ['visits' => ['org_id', 'care_plan_item_id'], 'care_plan_items' => ['id', 'care_plan_id'], 'care_plans' => ['id', 'org_id']],
        ],
    ];

    public function up(): void
    {
        $this->precheck();

        foreach ($this->parents() as $parent) {
            DB::statement("ALTER TABLE {$parent} ADD CONSTRAINT {$parent}_id_org_id_unique UNIQUE (id, org_id)");
        }
        foreach (self::COMPOSITE as [$table, $column, $parent, $name]) {
            DB::statement("ALTER TABLE {$table} DROP CONSTRAINT {$name}, ADD CONSTRAINT {$name}
                FOREIGN KEY ({$column}, org_id) REFERENCES {$parent} (id, org_id) ON DELETE RESTRICT");
        }

        DB::unprepared(<<<'SQL'
            ALTER TABLE visits ADD CONSTRAINT visits_care_plan_item_id_foreign
                FOREIGN KEY (care_plan_item_id) REFERENCES care_plan_items (id) ON DELETE RESTRICT;
            CREATE INDEX visits_care_plan_item_id_index ON visits (care_plan_item_id) WHERE care_plan_item_id IS NOT NULL;

            -- Helpers for parents whose own policy is narrower than the organization. clintra_rls creates
            -- them and holds CREATE on schema public for this step only. migrate:fresh keeps functions,
            -- so a replay drops them first, as clintra_owner (api/docs/rls.md, "migrate:fresh is idempotent").
            DROP FUNCTION IF EXISTS public.visit_in_current_org(uuid), public.care_plan_item_in_current_org(uuid);
            GRANT SELECT (id, org_id) ON visits, care_plans TO clintra_rls;
            GRANT SELECT (id, care_plan_id) ON care_plan_items TO clintra_rls;
            GRANT CREATE ON SCHEMA public TO clintra_rls;
            SET ROLE clintra_rls;
            CREATE FUNCTION public.visit_in_current_org(p_id uuid) RETURNS boolean
                LANGUAGE sql STABLE SECURITY DEFINER SET search_path TO 'public', 'pg_temp'
                AS $$ SELECT EXISTS (SELECT 1 FROM visits WHERE id = p_id AND org_id = current_org()) $$;
            CREATE FUNCTION public.care_plan_item_in_current_org(p_id uuid) RETURNS boolean
                LANGUAGE sql STABLE SECURITY DEFINER SET search_path TO 'public', 'pg_temp'
                AS $$ SELECT EXISTS (SELECT 1 FROM care_plan_items i JOIN care_plans c ON c.id = i.care_plan_id
                                      WHERE i.id = p_id AND c.org_id = current_org()) $$;
            RESET ROLE;
            REVOKE CREATE ON SCHEMA public FROM clintra_rls;
            REVOKE EXECUTE ON FUNCTION public.visit_in_current_org(uuid), public.care_plan_item_in_current_org(uuid) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION public.visit_in_current_org(uuid), public.care_plan_item_in_current_org(uuid)
                TO clintra_app, clintra_owner;

            -- Rows without an org_id of their own: the policy checks each reference. A payment's invoice is
            -- checked through the invoices policy (a payment's branch is its invoice's), which the planner
            -- can hash for a scan or probe by key for one row; a per-row helper call cost 0.2 ms a row.
            ALTER POLICY care_plan_items_scope ON care_plan_items
                USING (care_plan_id IN (SELECT care_plans.id FROM care_plans WHERE care_plans.org_id = current_org()
                        AND care_plans.location_id IN (SELECT allowed_locations.allowed_locations FROM allowed_locations() allowed_locations(allowed_locations))
                        AND care_plans.practitioner_id IN (SELECT allowed_practitioners.allowed_practitioners FROM allowed_practitioners() allowed_practitioners(allowed_practitioners)))
                    AND service_id IN (SELECT services.id FROM services WHERE services.org_id = current_org())
                    AND (visit_id IS NULL OR visit_in_current_org(visit_id))
                    AND (depends_on_item_id IS NULL OR care_plan_item_in_current_org(depends_on_item_id)))
                WITH CHECK (care_plan_id IN (SELECT care_plans.id FROM care_plans WHERE care_plans.org_id = current_org()
                        AND care_plans.location_id IN (SELECT allowed_locations.allowed_locations FROM allowed_locations() allowed_locations(allowed_locations))
                        AND care_plans.practitioner_id IN (SELECT allowed_practitioners.allowed_practitioners FROM allowed_practitioners() allowed_practitioners(allowed_practitioners)))
                    AND service_id IN (SELECT services.id FROM services WHERE services.org_id = current_org())
                    AND (visit_id IS NULL OR visit_in_current_org(visit_id))
                    AND (depends_on_item_id IS NULL OR care_plan_item_in_current_org(depends_on_item_id)));

            ALTER POLICY cash_close_scope ON cash_close
                USING (location_id IN (SELECT locations.id FROM locations WHERE locations.org_id = current_org())
                    AND location_id IN (SELECT allowed_locations.allowed_locations FROM allowed_locations() allowed_locations(allowed_locations))
                    AND closed_by IN (SELECT memberships.id FROM memberships WHERE memberships.org_id = current_org()))
                WITH CHECK (location_id IN (SELECT locations.id FROM locations WHERE locations.org_id = current_org())
                    AND location_id IN (SELECT allowed_locations.allowed_locations FROM allowed_locations() allowed_locations(allowed_locations))
                    AND closed_by IN (SELECT memberships.id FROM memberships WHERE memberships.org_id = current_org()));

            ALTER POLICY invoice_items_scope ON invoice_items
                USING (invoice_id IN (SELECT invoices.id FROM invoices WHERE invoices.org_id = current_org()
                        AND invoices.location_id IN (SELECT allowed_locations.allowed_locations FROM allowed_locations() allowed_locations(allowed_locations)))
                    AND service_id IN (SELECT services.id FROM services WHERE services.org_id = current_org()))
                WITH CHECK (invoice_id IN (SELECT invoices.id FROM invoices WHERE invoices.org_id = current_org()
                        AND invoices.location_id IN (SELECT allowed_locations.allowed_locations FROM allowed_locations() allowed_locations(allowed_locations)))
                    AND service_id IN (SELECT services.id FROM services WHERE services.org_id = current_org()));

            ALTER POLICY payments_scope ON payments
                USING (location_id IN (SELECT locations.id FROM locations WHERE locations.org_id = current_org())
                    AND location_id IN (SELECT allowed_locations.allowed_locations FROM allowed_locations() allowed_locations(allowed_locations))
                    AND invoice_id IN (SELECT invoices.id FROM invoices WHERE invoices.org_id = current_org())
                    AND created_by IN (SELECT memberships.id FROM memberships WHERE memberships.org_id = current_org()))
                WITH CHECK (location_id IN (SELECT locations.id FROM locations WHERE locations.org_id = current_org())
                    AND location_id IN (SELECT allowed_locations.allowed_locations FROM allowed_locations() allowed_locations(allowed_locations))
                    AND invoice_id IN (SELECT invoices.id FROM invoices WHERE invoices.org_id = current_org())
                    AND created_by IN (SELECT memberships.id FROM memberships WHERE memberships.org_id = current_org()));

            ALTER POLICY schedules_scope ON schedules
                USING (practitioner_id IN (SELECT practitioners.id FROM practitioners WHERE practitioners.org_id = current_org())
                    AND location_id IN (SELECT locations.id FROM locations WHERE locations.org_id = current_org()))
                WITH CHECK (practitioner_id IN (SELECT practitioners.id FROM practitioners WHERE practitioners.org_id = current_org())
                    AND location_id IN (SELECT locations.id FROM locations WHERE locations.org_id = current_org()));

            ALTER POLICY service_price_overrides_scope ON service_price_overrides
                USING (service_id IN (SELECT services.id FROM services WHERE services.org_id = current_org())
                    AND (practitioner_id IS NULL OR practitioner_id IN (SELECT practitioners.id FROM practitioners WHERE practitioners.org_id = current_org()))
                    AND (location_id IS NULL OR location_id IN (SELECT locations.id FROM locations WHERE locations.org_id = current_org())))
                WITH CHECK (service_id IN (SELECT services.id FROM services WHERE services.org_id = current_org())
                    AND (practitioner_id IS NULL OR practitioner_id IN (SELECT practitioners.id FROM practitioners WHERE practitioners.org_id = current_org()))
                    AND (location_id IS NULL OR location_id IN (SELECT locations.id FROM locations WHERE locations.org_id = current_org())));

            ALTER POLICY visit_form_data_scope ON visit_form_data
                USING (visit_id IN (SELECT visits.id FROM visits WHERE visits.org_id = current_org()
                        AND visits.location_id IN (SELECT allowed_locations.allowed_locations FROM allowed_locations() allowed_locations(allowed_locations))
                        AND visits.practitioner_id IN (SELECT allowed_practitioners.allowed_practitioners FROM allowed_practitioners() allowed_practitioners(allowed_practitioners)))
                    AND form_definition_id IN (SELECT form_definitions.id FROM form_definitions))
                WITH CHECK (visit_id IN (SELECT visits.id FROM visits WHERE visits.org_id = current_org()
                        AND visits.location_id IN (SELECT allowed_locations.allowed_locations FROM allowed_locations() allowed_locations(allowed_locations))
                        AND visits.practitioner_id IN (SELECT allowed_practitioners.allowed_practitioners FROM allowed_practitioners() allowed_practitioners(allowed_practitioners)))
                    AND form_definition_id IN (SELECT form_definitions.id FROM form_definitions));

            -- Parents whose org_id may be null (system templates): no composite key can name them.
            ALTER POLICY care_plans_scope ON care_plans
                USING (org_id = current_org()
                    AND location_id IN (SELECT allowed_locations.allowed_locations FROM allowed_locations() allowed_locations(allowed_locations))
                    AND practitioner_id IN (SELECT allowed_practitioners.allowed_practitioners FROM allowed_practitioners() allowed_practitioners(allowed_practitioners))
                    AND template_id IN (SELECT specialty_templates.id FROM specialty_templates
                        WHERE specialty_templates.org_id = current_org() OR specialty_templates.org_id IS NULL))
                WITH CHECK (org_id = current_org()
                    AND location_id IN (SELECT allowed_locations.allowed_locations FROM allowed_locations() allowed_locations(allowed_locations))
                    AND practitioner_id IN (SELECT allowed_practitioners.allowed_practitioners FROM allowed_practitioners() allowed_practitioners(allowed_practitioners))
                    AND template_id IN (SELECT specialty_templates.id FROM specialty_templates
                        WHERE specialty_templates.org_id = current_org() OR specialty_templates.org_id IS NULL));

            ALTER POLICY practitioners_scope ON practitioners
                USING (org_id = current_org()
                    AND specialty_id IN (SELECT specialty_templates.id FROM specialty_templates
                        WHERE specialty_templates.org_id = current_org() OR specialty_templates.org_id IS NULL))
                WITH CHECK (org_id = current_org()
                    AND specialty_id IN (SELECT specialty_templates.id FROM specialty_templates
                        WHERE specialty_templates.org_id = current_org() OR specialty_templates.org_id IS NULL));

            -- care_plan_items has no org_id, so the new visits key cannot carry it.
            ALTER POLICY visits_scope ON visits
                USING (org_id = current_org()
                    AND location_id IN (SELECT allowed_locations.allowed_locations FROM allowed_locations() allowed_locations(allowed_locations))
                    AND practitioner_id IN (SELECT allowed_practitioners.allowed_practitioners FROM allowed_practitioners() allowed_practitioners(allowed_practitioners))
                    AND (care_plan_item_id IS NULL OR care_plan_item_in_current_org(care_plan_item_id)))
                WITH CHECK (org_id = current_org()
                    AND location_id IN (SELECT allowed_locations.allowed_locations FROM allowed_locations() allowed_locations(allowed_locations))
                    AND practitioner_id IN (SELECT allowed_practitioners.allowed_practitioners FROM allowed_practitioners() allowed_practitioners(allowed_practitioners))
                    AND (care_plan_item_id IS NULL OR care_plan_item_in_current_org(care_plan_item_id)));
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER POLICY care_plan_items_scope ON care_plan_items
                USING (care_plan_id IN (SELECT care_plans.id FROM care_plans WHERE care_plans.org_id = current_org()
                        AND care_plans.location_id IN (SELECT allowed_locations.allowed_locations FROM allowed_locations() allowed_locations(allowed_locations))
                        AND care_plans.practitioner_id IN (SELECT allowed_practitioners.allowed_practitioners FROM allowed_practitioners() allowed_practitioners(allowed_practitioners))))
                WITH CHECK (care_plan_id IN (SELECT care_plans.id FROM care_plans WHERE care_plans.org_id = current_org()
                        AND care_plans.location_id IN (SELECT allowed_locations.allowed_locations FROM allowed_locations() allowed_locations(allowed_locations))
                        AND care_plans.practitioner_id IN (SELECT allowed_practitioners.allowed_practitioners FROM allowed_practitioners() allowed_practitioners(allowed_practitioners))));

            ALTER POLICY cash_close_scope ON cash_close
                USING (location_id IN (SELECT locations.id FROM locations WHERE locations.org_id = current_org())
                    AND location_id IN (SELECT allowed_locations.allowed_locations FROM allowed_locations() allowed_locations(allowed_locations)))
                WITH CHECK (location_id IN (SELECT locations.id FROM locations WHERE locations.org_id = current_org())
                    AND location_id IN (SELECT allowed_locations.allowed_locations FROM allowed_locations() allowed_locations(allowed_locations)));

            ALTER POLICY invoice_items_scope ON invoice_items
                USING (invoice_id IN (SELECT invoices.id FROM invoices WHERE invoices.org_id = current_org()
                        AND invoices.location_id IN (SELECT allowed_locations.allowed_locations FROM allowed_locations() allowed_locations(allowed_locations))))
                WITH CHECK (invoice_id IN (SELECT invoices.id FROM invoices WHERE invoices.org_id = current_org()
                        AND invoices.location_id IN (SELECT allowed_locations.allowed_locations FROM allowed_locations() allowed_locations(allowed_locations))));

            ALTER POLICY payments_scope ON payments
                USING (location_id IN (SELECT locations.id FROM locations WHERE locations.org_id = current_org())
                    AND location_id IN (SELECT allowed_locations.allowed_locations FROM allowed_locations() allowed_locations(allowed_locations)))
                WITH CHECK (location_id IN (SELECT locations.id FROM locations WHERE locations.org_id = current_org())
                    AND location_id IN (SELECT allowed_locations.allowed_locations FROM allowed_locations() allowed_locations(allowed_locations)));

            ALTER POLICY schedules_scope ON schedules
                USING (practitioner_id IN (SELECT practitioners.id FROM practitioners WHERE practitioners.org_id = current_org()))
                WITH CHECK (practitioner_id IN (SELECT practitioners.id FROM practitioners WHERE practitioners.org_id = current_org()));

            ALTER POLICY service_price_overrides_scope ON service_price_overrides
                USING (service_id IN (SELECT services.id FROM services WHERE services.org_id = current_org()))
                WITH CHECK (service_id IN (SELECT services.id FROM services WHERE services.org_id = current_org()));

            ALTER POLICY visit_form_data_scope ON visit_form_data
                USING (visit_id IN (SELECT visits.id FROM visits WHERE visits.org_id = current_org()
                        AND visits.location_id IN (SELECT allowed_locations.allowed_locations FROM allowed_locations() allowed_locations(allowed_locations))
                        AND visits.practitioner_id IN (SELECT allowed_practitioners.allowed_practitioners FROM allowed_practitioners() allowed_practitioners(allowed_practitioners))))
                WITH CHECK (visit_id IN (SELECT visits.id FROM visits WHERE visits.org_id = current_org()
                        AND visits.location_id IN (SELECT allowed_locations.allowed_locations FROM allowed_locations() allowed_locations(allowed_locations))
                        AND visits.practitioner_id IN (SELECT allowed_practitioners.allowed_practitioners FROM allowed_practitioners() allowed_practitioners(allowed_practitioners))));

            ALTER POLICY care_plans_scope ON care_plans
                USING (org_id = current_org()
                    AND location_id IN (SELECT allowed_locations.allowed_locations FROM allowed_locations() allowed_locations(allowed_locations))
                    AND practitioner_id IN (SELECT allowed_practitioners.allowed_practitioners FROM allowed_practitioners() allowed_practitioners(allowed_practitioners)))
                WITH CHECK (org_id = current_org()
                    AND location_id IN (SELECT allowed_locations.allowed_locations FROM allowed_locations() allowed_locations(allowed_locations))
                    AND practitioner_id IN (SELECT allowed_practitioners.allowed_practitioners FROM allowed_practitioners() allowed_practitioners(allowed_practitioners)));

            ALTER POLICY practitioners_scope ON practitioners
                USING (org_id = current_org())
                WITH CHECK (org_id = current_org());

            ALTER POLICY visits_scope ON visits
                USING (org_id = current_org()
                    AND location_id IN (SELECT allowed_locations.allowed_locations FROM allowed_locations() allowed_locations(allowed_locations))
                    AND practitioner_id IN (SELECT allowed_practitioners.allowed_practitioners FROM allowed_practitioners() allowed_practitioners(allowed_practitioners)))
                WITH CHECK (org_id = current_org()
                    AND location_id IN (SELECT allowed_locations.allowed_locations FROM allowed_locations() allowed_locations(allowed_locations))
                    AND practitioner_id IN (SELECT allowed_practitioners.allowed_practitioners FROM allowed_practitioners() allowed_practitioners(allowed_practitioners)));

            DROP FUNCTION public.visit_in_current_org(uuid), public.care_plan_item_in_current_org(uuid);
            REVOKE SELECT (id, org_id) ON visits, care_plans FROM clintra_rls;
            REVOKE SELECT (id, care_plan_id) ON care_plan_items FROM clintra_rls;

            DROP INDEX visits_care_plan_item_id_index;
            ALTER TABLE visits DROP CONSTRAINT visits_care_plan_item_id_foreign;
            SQL);

        foreach (self::COMPOSITE as [$table, $column, $parent, $name]) {
            DB::statement("ALTER TABLE {$table} DROP CONSTRAINT {$name}, ADD CONSTRAINT {$name}
                FOREIGN KEY ({$column}) REFERENCES {$parent} (id) ON DELETE RESTRICT");
        }
        foreach ($this->parents() as $parent) {
            DB::statement("ALTER TABLE {$parent} DROP CONSTRAINT {$parent}_id_org_id_unique");
        }
    }

    /** @return list<string> */
    private function parents(): array
    {
        return array_values(array_unique(array_column(self::COMPOSITE, 2)));
    }

    /**
     * Counts, as clintra_rls, every existing row a composite key, a policy
     * term or the visits key would refuse or hide, and aborts with the
     * counts when any exists. clintra_rls reads the columns it needs for
     * this step only: SELECT is granted where it lacks it and revoked again.
     */
    private function precheck(): void
    {
        $columns = [];
        $counts = [];
        foreach (self::COMPOSITE as [$table, $column, $parent]) {
            $columns[$table] = [...($columns[$table] ?? []), $column, 'org_id'];
            $columns[$parent] = [...($columns[$parent] ?? []), 'id', 'org_id'];
            $counts["{$table}.{$column}"] = "SELECT count(*) FROM {$table} x JOIN {$parent} p ON p.id = x.{$column} WHERE p.org_id <> x.org_id";
        }
        foreach (self::POLICY_CHECKS as $name => [$sql, $reads]) {
            foreach ($reads as $table => $cols) {
                $columns[$table] = [...($columns[$table] ?? []), ...$cols];
            }
            $counts[$name] = $sql;
        }

        $granted = [];
        foreach ($columns as $table => $cols) {
            foreach (array_unique($cols) as $column) {
                if (! DB::selectOne("SELECT has_column_privilege('clintra_rls', ?::regclass, ?, 'SELECT') AS ok", [$table, $column])->ok) {
                    $granted[$table][] = $column;
                }
            }
        }
        foreach ($granted as $table => $cols) {
            DB::statement('GRANT SELECT ('.implode(', ', $cols).") ON {$table} TO clintra_rls");
        }

        // jsonb_build_object takes at most 100 arguments: one object per check, merged.
        $objects = implode("\n                    || ", array_map(
            fn ($name, $sql) => "jsonb_build_object('{$name}', ({$sql}))", array_keys($counts), $counts));
        DB::unprepared(<<<SQL
            SET ROLE clintra_rls;
            DO \$\$
            DECLARE v_counts jsonb;
            BEGIN
                SELECT {$objects} INTO v_counts;
                SELECT jsonb_object_agg(key, value) INTO v_counts FROM jsonb_each(v_counts) WHERE value::text::bigint > 0;
                IF v_counts IS NOT NULL THEN
                    RAISE EXCEPTION 'tenant boundary: rows referencing another organization exist; nothing was changed: %', v_counts
                        USING HINT = 'Review these rows and remove or repair them by hand, then run the migration again.';
                END IF;
            END
            \$\$;
            RESET ROLE;
            SQL);

        foreach ($granted as $table => $cols) {
            DB::statement('REVOKE SELECT ('.implode(', ', $cols).") ON {$table} FROM clintra_rls");
        }
    }
};

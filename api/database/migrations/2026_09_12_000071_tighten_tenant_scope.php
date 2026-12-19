<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Tenant scope, first step (docs/schema.md, "Row level security"):
 *
 * A. Refuses to run while rows linking two organizations exist (counted as
 *    clintra_rls, which bypasses row level security; nothing is changed).
 * B. allowed_locations() / allowed_practitioners() only ever return
 *    branches and doctors of the caller's own active membership in a live
 *    organization.
 * C. membership_locations, membership_practitioners, practitioner_locations:
 *    both sides in the caller's organization.
 * D. payments, cash_close, day_state: the branch (and doctor) in the
 *    caller's organization as well as in its scope.
 * E. clintra_app keeps only the writes the API makes.
 * G. No function role keeps CREATE on schema public.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            -- ===== A. Pre-check: abort, never repair, when cross-organization rows already exist =====
            -- clintra_rls is BYPASSRLS, so the counts see every organization; FORCE RLS stays on.
            GRANT SELECT (id, org_id) ON invoices TO clintra_rls;
            GRANT SELECT (id, practitioner_id, location_id) ON practitioner_locations, day_state TO clintra_rls;
            GRANT SELECT (id, invoice_id, location_id) ON payments TO clintra_rls;
            GRANT SELECT (id, location_id, closed_by) ON cash_close TO clintra_rls;
            SET ROLE clintra_rls;
            DO $$
            DECLARE v_counts jsonb;
            BEGIN
                SELECT jsonb_build_object(
                    'membership_locations', (SELECT count(*) FROM membership_locations ml
                        JOIN memberships m ON m.id = ml.membership_id JOIN locations l ON l.id = ml.location_id
                        WHERE l.org_id <> m.org_id),
                    'membership_practitioners', (SELECT count(*) FROM membership_practitioners mp
                        JOIN memberships m ON m.id = mp.membership_id JOIN practitioners p ON p.id = mp.practitioner_id
                        WHERE p.org_id <> m.org_id),
                    'memberships.practitioner_id', (SELECT count(*) FROM memberships m
                        JOIN practitioners p ON p.id = m.practitioner_id WHERE p.org_id <> m.org_id),
                    'practitioner_locations', (SELECT count(*) FROM practitioner_locations pl
                        JOIN practitioners p ON p.id = pl.practitioner_id JOIN locations l ON l.id = pl.location_id
                        WHERE l.org_id <> p.org_id),
                    'day_state', (SELECT count(*) FROM day_state d
                        JOIN practitioners p ON p.id = d.practitioner_id JOIN locations l ON l.id = d.location_id
                        WHERE l.org_id <> p.org_id),
                    'payments', (SELECT count(*) FROM payments y
                        JOIN invoices i ON i.id = y.invoice_id JOIN locations l ON l.id = y.location_id
                        WHERE l.org_id <> i.org_id),
                    'cash_close', (SELECT count(*) FROM cash_close c
                        JOIN locations l ON l.id = c.location_id JOIN memberships m ON m.id = c.closed_by
                        WHERE m.org_id <> l.org_id)
                ) INTO v_counts;

                IF EXISTS (SELECT 1 FROM jsonb_each_text(v_counts) WHERE value::bigint > 0) THEN
                    RAISE EXCEPTION 'tenant boundary: rows linking two organizations exist; nothing was changed: %', v_counts
                        USING HINT = 'Review these rows and remove or repair them by hand, then run the migration again.';
                END IF;
            END
            $$;
            RESET ROLE;
            REVOKE SELECT (id, org_id) ON invoices FROM clintra_rls;
            REVOKE SELECT (id, practitioner_id, location_id) ON practitioner_locations, day_state FROM clintra_rls;
            REVOKE SELECT (id, invoice_id, location_id) ON payments FROM clintra_rls;
            REVOKE SELECT (id, location_id, closed_by) ON cash_close FROM clintra_rls;

            -- ===== B. allowed_locations() / allowed_practitioners() =====
            -- Every branch: the caller's own active membership in a live organization (m.org_id = current_org(),
            -- which already requires is_active and disabled_at IS NULL), and only branches/doctors of that org.
            -- CREATE OR REPLACE keeps the owner (clintra_rls), SECURITY DEFINER and the EXECUTE grants.
            -- The membership is resolved once (me) and shared by every branch, so current_org() and
            -- current_membership() run once per call, not once per branch.
            CREATE OR REPLACE FUNCTION public.allowed_locations()
             RETURNS SETOF uuid
             LANGUAGE sql
             STABLE SECURITY DEFINER
             SET search_path TO 'public', 'pg_temp'
            AS $function$
                    WITH me AS MATERIALIZED (
                        SELECT m.id, m.org_id, m.location_scope FROM memberships m
                        WHERE m.id = current_membership() AND m.org_id = current_org()
                    )
                    SELECT l.id FROM me JOIN locations l ON l.org_id = me.org_id
                    WHERE me.location_scope = 'all'
                    UNION
                    SELECT l.id FROM me
                    JOIN membership_locations ml ON ml.membership_id = me.id
                    JOIN locations l ON l.id = ml.location_id AND l.org_id = me.org_id
                    WHERE me.location_scope = 'listed'
                $function$;

            CREATE OR REPLACE FUNCTION public.allowed_practitioners()
             RETURNS SETOF uuid
             LANGUAGE sql
             STABLE SECURITY DEFINER
             SET search_path TO 'public', 'pg_temp'
            AS $function$
                    WITH me AS MATERIALIZED (
                        SELECT m.id, m.org_id, m.practitioner_scope, m.practitioner_id FROM memberships m
                        WHERE m.id = current_membership() AND m.org_id = current_org()
                    )
                    SELECT p.id FROM me JOIN practitioners p ON p.org_id = me.org_id
                    WHERE me.practitioner_scope = 'all'
                    UNION
                    SELECT p.id FROM me
                    JOIN membership_practitioners mp ON mp.membership_id = me.id
                    JOIN practitioners p ON p.id = mp.practitioner_id AND p.org_id = me.org_id
                    WHERE me.practitioner_scope = 'listed'
                    UNION
                    SELECT p.id FROM me
                    JOIN practitioners p ON p.id = me.practitioner_id AND p.org_id = me.org_id
                    WHERE me.practitioner_scope = 'self'
                $function$;

            -- ===== C. Link tables: both sides in current_org(), for USING and WITH CHECK =====
            ALTER POLICY membership_locations_scope ON membership_locations
                USING (membership_id IN (SELECT memberships.id FROM memberships WHERE memberships.org_id = current_org())
                    AND location_id IN (SELECT locations.id FROM locations WHERE locations.org_id = current_org()))
                WITH CHECK (membership_id IN (SELECT memberships.id FROM memberships WHERE memberships.org_id = current_org())
                    AND location_id IN (SELECT locations.id FROM locations WHERE locations.org_id = current_org()));

            ALTER POLICY membership_practitioners_scope ON membership_practitioners
                USING (membership_id IN (SELECT memberships.id FROM memberships WHERE memberships.org_id = current_org())
                    AND practitioner_id IN (SELECT practitioners.id FROM practitioners WHERE practitioners.org_id = current_org()))
                WITH CHECK (membership_id IN (SELECT memberships.id FROM memberships WHERE memberships.org_id = current_org())
                    AND practitioner_id IN (SELECT practitioners.id FROM practitioners WHERE practitioners.org_id = current_org()));

            ALTER POLICY practitioner_locations_scope ON practitioner_locations
                USING (practitioner_id IN (SELECT practitioners.id FROM practitioners WHERE practitioners.org_id = current_org())
                    AND location_id IN (SELECT locations.id FROM locations WHERE locations.org_id = current_org()))
                WITH CHECK (practitioner_id IN (SELECT practitioners.id FROM practitioners WHERE practitioners.org_id = current_org())
                    AND location_id IN (SELECT locations.id FROM locations WHERE locations.org_id = current_org()));

            -- ===== D. payments, cash_close, day_state: an explicit org term through the location (and doctor) =====
            ALTER POLICY payments_scope ON payments
                USING (location_id IN (SELECT locations.id FROM locations WHERE locations.org_id = current_org())
                    AND location_id IN (SELECT allowed_locations.allowed_locations FROM allowed_locations() allowed_locations(allowed_locations)))
                WITH CHECK (location_id IN (SELECT locations.id FROM locations WHERE locations.org_id = current_org())
                    AND location_id IN (SELECT allowed_locations.allowed_locations FROM allowed_locations() allowed_locations(allowed_locations)));

            ALTER POLICY cash_close_scope ON cash_close
                USING (location_id IN (SELECT locations.id FROM locations WHERE locations.org_id = current_org())
                    AND location_id IN (SELECT allowed_locations.allowed_locations FROM allowed_locations() allowed_locations(allowed_locations)))
                WITH CHECK (location_id IN (SELECT locations.id FROM locations WHERE locations.org_id = current_org())
                    AND location_id IN (SELECT allowed_locations.allowed_locations FROM allowed_locations() allowed_locations(allowed_locations)));

            ALTER POLICY day_state_scope ON day_state
                USING (location_id IN (SELECT locations.id FROM locations WHERE locations.org_id = current_org())
                    AND practitioner_id IN (SELECT practitioners.id FROM practitioners WHERE practitioners.org_id = current_org())
                    AND location_id IN (SELECT allowed_locations.allowed_locations FROM allowed_locations() allowed_locations(allowed_locations))
                    AND practitioner_id IN (SELECT allowed_practitioners.allowed_practitioners FROM allowed_practitioners() allowed_practitioners(allowed_practitioners)))
                WITH CHECK (location_id IN (SELECT locations.id FROM locations WHERE locations.org_id = current_org())
                    AND practitioner_id IN (SELECT practitioners.id FROM practitioners WHERE practitioners.org_id = current_org())
                    AND location_id IN (SELECT allowed_locations.allowed_locations FROM allowed_locations() allowed_locations(allowed_locations))
                    AND practitioner_id IN (SELECT allowed_practitioners.allowed_practitioners FROM allowed_practitioners() allowed_practitioners(allowed_practitioners)));

            -- ===== E. clintra_app: write grants narrowed to what the API writes =====
            -- Tables the API never writes: SELECT stays (reads are RLS-scoped), every write goes.
            REVOKE INSERT, UPDATE, DELETE ON organizations, users, activation_codes, locations, specialty_templates,
                form_definitions, practitioner_locations, sync_ops, sync_review FROM clintra_app;
            -- device: only the applier's clock-skew stamp.
            REVOKE INSERT, UPDATE, DELETE ON device FROM clintra_app;
            GRANT UPDATE (clock_skew_ms, clock_skew_observed_at) ON device TO clintra_app;
            -- memberships: created only by add_staff_member / register / provisioning (definer functions), never
            -- deleted; updated by sync (whole row as the device holds it) and by POST /api/staff/{id} (permissions).
            -- id, rev and username are never written by clintra_app.
            REVOKE INSERT, UPDATE, DELETE ON memberships FROM clintra_app;
            GRANT UPDATE (user_id, org_id, role, location_scope, practitioner_scope, practitioner_id, pin_hash, pin_salt,
                is_active, display_name, permissions) ON memberships TO clintra_app;
            -- practitioners: the applier refuses create and delete (profile rule); updates only.
            REVOKE INSERT, DELETE ON practitioners FROM clintra_app;
            -- The applier refuses every delete of these (care_plan_immutable, message_immutable).
            REVOKE DELETE ON care_plans, care_plan_items, messages FROM clintra_app;
            -- personal_access_tokens (no RLS): Sanctum's insert, ApplyMembership's last_used_at; deletes are the
            -- definer functions' and the CLI's. abilities (the membership binding) is never rewritten.
            REVOKE INSERT, UPDATE, DELETE ON personal_access_tokens FROM clintra_app;
            GRANT INSERT (tokenable_type, tokenable_id, name, token, abilities, expires_at, created_at, updated_at)
                ON personal_access_tokens TO clintra_app;
            GRANT UPDATE (last_used_at, updated_at) ON personal_access_tokens TO clintra_app;

            -- ===== G. CREATE on schema public: no function role keeps it =====
            -- No definer function runs dynamic SQL. Later migrations that add or replace a function
            -- as one of these roles grant CREATE for that step and revoke it again (as 000062 does for clintra_support).
            REVOKE CREATE ON SCHEMA public FROM clintra_rls, clintra_provision, clintra_mint, clintra_register,
                clintra_staff, clintra_auth;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            GRANT CREATE ON SCHEMA public TO clintra_rls, clintra_provision, clintra_mint, clintra_register, clintra_staff, clintra_auth;

            ALTER POLICY membership_locations_scope ON membership_locations
                USING ((membership_id IN ( SELECT memberships.id
               FROM memberships
              WHERE (memberships.org_id = current_org()))))
                WITH CHECK ((membership_id IN ( SELECT memberships.id
               FROM memberships
              WHERE (memberships.org_id = current_org()))));
            ALTER POLICY membership_practitioners_scope ON membership_practitioners
                USING ((membership_id IN ( SELECT memberships.id
               FROM memberships
              WHERE (memberships.org_id = current_org()))))
                WITH CHECK ((membership_id IN ( SELECT memberships.id
               FROM memberships
              WHERE (memberships.org_id = current_org()))));
            ALTER POLICY practitioner_locations_scope ON practitioner_locations
                USING ((practitioner_id IN ( SELECT practitioners.id
               FROM practitioners
              WHERE (practitioners.org_id = current_org()))))
                WITH CHECK ((practitioner_id IN ( SELECT practitioners.id
               FROM practitioners
              WHERE (practitioners.org_id = current_org()))));
            ALTER POLICY payments_scope ON payments
                USING ((location_id IN ( SELECT allowed_locations.allowed_locations
               FROM allowed_locations() allowed_locations(allowed_locations))))
                WITH CHECK ((location_id IN ( SELECT allowed_locations.allowed_locations
               FROM allowed_locations() allowed_locations(allowed_locations))));
            ALTER POLICY cash_close_scope ON cash_close
                USING ((location_id IN ( SELECT allowed_locations.allowed_locations
               FROM allowed_locations() allowed_locations(allowed_locations))))
                WITH CHECK ((location_id IN ( SELECT allowed_locations.allowed_locations
               FROM allowed_locations() allowed_locations(allowed_locations))));
            ALTER POLICY day_state_scope ON day_state
                USING (((location_id IN ( SELECT allowed_locations.allowed_locations
               FROM allowed_locations() allowed_locations(allowed_locations))) AND (practitioner_id IN ( SELECT allowed_practitioners.allowed_practitioners
               FROM allowed_practitioners() allowed_practitioners(allowed_practitioners)))))
                WITH CHECK (((location_id IN ( SELECT allowed_locations.allowed_locations
               FROM allowed_locations() allowed_locations(allowed_locations))) AND (practitioner_id IN ( SELECT allowed_practitioners.allowed_practitioners
               FROM allowed_practitioners() allowed_practitioners(allowed_practitioners)))));

            CREATE OR REPLACE FUNCTION public.allowed_locations()
             RETURNS SETOF uuid
             LANGUAGE sql
             STABLE SECURITY DEFINER
             SET search_path TO 'public', 'pg_temp'
            AS $function$
                    SELECT l.id FROM locations l
                    WHERE l.org_id = current_org()
                      AND EXISTS (
                          SELECT 1 FROM memberships m
                          WHERE m.id = current_membership() AND m.location_scope = 'all'
                      )
                    UNION
                    SELECT ml.location_id FROM membership_locations ml
                    JOIN memberships m ON m.id = ml.membership_id
                    WHERE m.id = current_membership() AND m.location_scope = 'listed'
                $function$;

            CREATE OR REPLACE FUNCTION public.allowed_practitioners()
             RETURNS SETOF uuid
             LANGUAGE sql
             STABLE SECURITY DEFINER
             SET search_path TO 'public', 'pg_temp'
            AS $function$
                    SELECT p.id FROM practitioners p
                    WHERE p.org_id = current_org()
                      AND EXISTS (
                          SELECT 1 FROM memberships m
                          WHERE m.id = current_membership() AND m.practitioner_scope = 'all'
                      )
                    UNION
                    SELECT mp.practitioner_id FROM membership_practitioners mp
                    JOIN memberships m ON m.id = mp.membership_id
                    WHERE m.id = current_membership() AND m.practitioner_scope = 'listed'
                    UNION
                    SELECT m.practitioner_id FROM memberships m
                    WHERE m.id = current_membership()
                      AND m.practitioner_scope = 'self'
                      AND m.practitioner_id IS NOT NULL
                $function$;

            REVOKE UPDATE (clock_skew_ms, clock_skew_observed_at) ON device FROM clintra_app;
            REVOKE UPDATE (user_id, org_id, role, location_scope, practitioner_scope, practitioner_id, pin_hash, pin_salt,
                is_active, display_name, permissions) ON memberships FROM clintra_app;
            REVOKE INSERT (tokenable_type, tokenable_id, name, token, abilities, expires_at, created_at, updated_at)
                ON personal_access_tokens FROM clintra_app;
            REVOKE UPDATE (last_used_at, updated_at) ON personal_access_tokens FROM clintra_app;
            GRANT INSERT, UPDATE, DELETE ON organizations, users, activation_codes, locations, specialty_templates, form_definitions,
                practitioner_locations, sync_ops, sync_review, device, memberships, practitioners, care_plans, care_plan_items, messages,
                personal_access_tokens TO clintra_app;
            SQL);
    }
};

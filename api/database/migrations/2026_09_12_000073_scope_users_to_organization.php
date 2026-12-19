<?php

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

    /** provision_organization's owner lookup as 000070 left it; down() restores this text. */
    private const PROVISION_BEFORE = " SELECT id, full_name INTO v_existing_user_id, v_existing_owner_name FROM users WHERE phone = v_user_phone;\n"
        ." IF FOUND THEN\n"
        ." IF payload ? 'owner_existing_confirmed' AND payload->>'owner_existing_confirmed' = 'false' THEN\n"
        ." RAISE EXCEPTION 'owner_phone_exists' USING ERRCODE='CL409', DETAIL=v_existing_owner_name;\n"
        ." END IF;\n"
        ." v_user_id := v_existing_user_id;\n"
        ." v_user_is_new := false;\n"
        ." ELSE\n"
        ." v_user_id := (payload->>'user_id')::uuid;\n"
        ." INSERT INTO users (id, full_name, phone, email, is_active)\n"
        ." VALUES (v_user_id, v_user_full_name, v_user_phone, NULL, true)\n"
        ." ON CONFLICT (phone) DO NOTHING;\n"
        ." IF NOT FOUND THEN\n"
        ." SELECT id, full_name INTO STRICT v_user_id, v_existing_owner_name FROM users WHERE phone = v_user_phone;\n"
        ." IF payload ? 'owner_existing_confirmed' AND payload->>'owner_existing_confirmed' = 'false' THEN\n"
        ." RAISE EXCEPTION 'owner_phone_exists' USING ERRCODE='CL409', DETAIL=v_existing_owner_name;\n"
        ." END IF;\n"
        ." v_user_is_new := false;\n"
        ." END IF;\n"
        ." END IF;\n";

    /** The owner is always a new user of the new organization; owner_existing_confirmed is accepted and has no effect. */
    private const PROVISION_AFTER = " -- The owner is a new user of the new organization, whatever other\n"
        ." -- organizations know the phone (users are per organization).\n"
        ." v_user_id := (payload->>'user_id')::uuid;\n"
        ." INSERT INTO users (id, org_id, full_name, phone, email, is_active)\n"
        ." VALUES (v_user_id, v_org_id, v_user_full_name, v_user_phone, NULL, true);\n";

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

        $this->patch('public.add_staff_member(jsonb)', [
            self::STAFF_BEFORE => self::STAFF_AFTER,
            self::STAFF_INSERT_BEFORE => self::STAFF_INSERT_AFTER,
        ]);
        $this->patch('public.provision_organization(jsonb)', [self::PROVISION_BEFORE => self::PROVISION_AFTER]);
    }

    public function down(): void
    {
        $this->patch('public.provision_organization(jsonb)', [self::PROVISION_AFTER => self::PROVISION_BEFORE]);
        $this->patch('public.add_staff_member(jsonb)', [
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

    /** Replaces each text exactly once in the function's definition and re-creates it (owner and grants are kept). */
    private function patch(string $signature, array $changes): void
    {
        $definition = DB::selectOne('SELECT pg_get_functiondef(?::regprocedure) AS body', [$signature])->body;
        foreach ($changes as $before => $after) {
            $count = 0;
            $definition = str_replace($before, $after, $definition, $count);
            if ($count !== 1) {
                throw new RuntimeException("{$signature}: expected text found {$count} times, not once: ".strtok($before, "\n"));
            }
        }
        DB::unprepared($definition);
    }
};

<?php

use Illuminate\Support\Collection;

/**
 * Structural guard for the provisioning role split
 * (2026_09_12_000009_split_provisioning_roles.php, api/docs/rls.md's "One
 * role per provisioning function"). register_device is reachable from an
 * unauthenticated public endpoint and runs SECURITY DEFINER as
 * clintra_register — a flaw in that function inherits whatever
 * clintra_register can do, so its privileges must never silently widen
 * past what the current function body actually touches. This test reads
 * information_schema directly (the same source of truth the grants audit
 * in api/docs/rls.md was built from) rather than trusting the migration's
 * intent — it must fail the moment a future migration grants clintra_register
 * or clintra_mint anything beyond their allowlist below, even if that
 * migration's own comment claims otherwise.
 */
function tableGrants(string $role): Collection
{
    $rows = test()->asOwner()->select(<<<'SQL'
        SELECT table_name, privilege_type
        FROM information_schema.role_table_grants
        WHERE grantee = ?
        ORDER BY table_name, privilege_type
    SQL, [$role]);

    return collect($rows)->groupBy('table_name')->map(
        fn ($rows) => $rows->pluck('privilege_type')->sort()->values()->all()
    );
}

function columnGrants(string $role, string $table, string $privilege): array
{
    $rows = test()->asOwner()->select(<<<'SQL'
        SELECT column_name
        FROM information_schema.role_column_grants
        WHERE grantee = ? AND table_name = ? AND privilege_type = ?
        ORDER BY column_name
    SQL, [$role, $table, $privilege]);

    return collect($rows)->pluck('column_name')->all();
}

test('clintra_register holds no write of any kind outside its allowlist, and no privilege at all on clinical or org-identity tables', function () {
    $grants = tableGrants('clintra_register');

    // Every table clintra_register has ANY grant on — this is the
    // allowlist itself; anything not named here is a hole by definition.
    expect($grants->keys()->sort()->values()->all())->toBe([
        'activation_codes', 'audit_log', 'device', 'locations',
        'memberships', 'organizations', 'practitioners', 'users',
    ]);

    // Read-only on everything except the two tables register_device
    // actually creates rows in.
    foreach (['organizations', 'locations', 'practitioners', 'memberships', 'users'] as $table) {
        expect($grants[$table])->toBe(['SELECT']);
    }

    // role_table_grants only surfaces whole-table privileges — the UPDATE
    // here is column-restricted (GRANT UPDATE (col, col) ...), so it shows
    // up only in role_column_grants, never here. Confirmed against
    // pg_class.relacl directly: clintra_register's ACL entry on
    // activation_codes is `r` (SELECT) only, with the UPDATE bit living in
    // pg_attribute.attacl for the two named columns instead.
    expect($grants['activation_codes'])->toBe(['SELECT']);
    expect(columnGrants('clintra_register', 'activation_codes', 'UPDATE'))
        ->toBe(['used_at', 'used_by_device_id']);

    // No column anywhere on activation_codes grants UPDATE except those
    // two — this is what actually proves the allowlist is column-exact,
    // not just table-exact.
    $allUpdateColumns = $this->asOwner()->select(<<<'SQL'
        SELECT column_name
        FROM information_schema.role_column_grants
        WHERE grantee = 'clintra_register' AND table_name = 'activation_codes' AND privilege_type = 'UPDATE'
        ORDER BY column_name
    SQL);
    expect(collect($allUpdateColumns)->pluck('column_name')->all())->toBe(['used_at', 'used_by_device_id']);

    expect($grants['device'])->toBe(['INSERT']);

    // register_device reads exactly two device columns, to compute the
    // next number series at a location
    // (2026_09_12_000024_add_device_number_series.php) — column-restricted
    // like the activation_codes UPDATE above, so it surfaces only in
    // role_column_grants. No other device column is readable, and no
    // column of device is writable beyond the whole-table INSERT.
    expect(columnGrants('clintra_register', 'device', 'SELECT'))->toBe(['location_id', 'series']);
    expect(columnGrants('clintra_register', 'device', 'UPDATE'))->toBe([]);

    // audit_log.seq is a Postgres identity column now
    // (2026_09_12_000010_sequence_backed_audit_seq.php) — SELECT MAX(seq)
    // was the only reason this role ever needed SELECT here, and an
    // identity column's underlying sequence needs no separate grant for a
    // role that already has INSERT on the table. INSERT-only, never
    // SELECT/UPDATE/DELETE, on an otherwise append-only table.
    expect($grants['audit_log'])->toBe(['INSERT']);

    // The specific hole this whole exercise was checking for: zero
    // privileges of any kind on clinical data or the tables that would let
    // a flaw here forge an org, a location, or a membership wholesale.
    $mustNeverAppear = [
        'patients', 'visits', 'invoices', 'payments',
        'practitioner_locations', 'specialty_templates', 'form_definitions',
    ];
    foreach ($mustNeverAppear as $table) {
        expect($grants->has($table))->toBeFalse("clintra_register must hold no privileges on {$table}");
    }
});

test('clintra_mint holds no write outside activation_codes and audit_log, and no privilege at all on clinical or org-identity tables', function () {
    $grants = tableGrants('clintra_mint');

    expect($grants->keys()->sort()->values()->all())->toBe([
        'activation_codes', 'audit_log', 'locations', 'memberships',
    ]);

    expect($grants['locations'])->toBe(['SELECT']);
    expect($grants['memberships'])->toBe(['SELECT']);
    expect($grants['activation_codes'])->toBe(['INSERT']);
    expect($grants['audit_log'])->toBe(['INSERT']);

    $mustNeverAppear = [
        'patients', 'visits', 'invoices', 'payments', 'organizations',
        'practitioners', 'practitioner_locations', 'users', 'device',
        'specialty_templates', 'form_definitions',
    ];
    foreach ($mustNeverAppear as $table) {
        expect($grants->has($table))->toBeFalse("clintra_mint must hold no privileges on {$table}");
    }
});

test('B5 admin device and mint roles have column-exact grants and no admin account read', function () {
    $mint = [
        ['organizations', 'SELECT', ['disabled_at', 'id']],
        ['locations', 'SELECT', ['id', 'org_id']],
        ['memberships', 'SELECT', ['is_active', 'org_id', 'role']],
        ['admin_sessions', 'SELECT', ['id', 'ip', 'user_agent']],
        ['admin_code_notices', 'INSERT', ['id', 'issued_at', 'org_id', 'purpose']],
        ['admin_approvals', 'UPDATE', ['approved_at', 'approved_by']],
    ];
    $device = [
        ['organizations', 'SELECT', ['id']],
        ['locations', 'SELECT', ['id', 'name', 'org_id']],
        ['memberships', 'SELECT', ['id', 'is_active', 'org_id', 'role']],
        ['device', 'SELECT', ['id', 'location_id', 'org_id', 'registered_at', 'revoked_at', 'series']],
        ['device', 'UPDATE', ['revoked_at']],
        ['sync_ledger', 'SELECT', ['applied_at', 'device_id', 'org_id']],
        ['personal_access_tokens', 'SELECT', ['tokenable_id', 'tokenable_type']],
        ['admin_sessions', 'SELECT', ['id', 'ip', 'user_agent']],
    ];
    foreach (['clintra_admin_mint' => $mint, 'clintra_admin_device' => $device] as $role => $expected) {
        foreach ($expected as [$table, $privilege, $columns]) {
            expect(columnGrants($role, $table, $privilege))->toBe($columns);
        }
        foreach (['patients','users','visit_form_data','prescriptions','prescription_items','messages',
            'message_templates','care_plans','care_plan_items','device_audit_log'] as $table) {
            expect(test()->asOwner()->selectOne('SELECT has_any_column_privilege(?, ?, ?) AS allowed', [$role, $table, 'SELECT'])->allowed)->toBeFalse();
        }
        expect(test()->asOwner()->selectOne('SELECT has_table_privilege(?, ?, ?) AS allowed', [$role, 'audit_log', 'SELECT'])->allowed)->toBeFalse();
    }
    expect(tableGrants('clintra_admin_mint')->all())->toBe(['admin_approvals' => ['INSERT', 'SELECT']]);
    expect(tableGrants('clintra_admin_device')->all())->toBe(['audit_log' => ['INSERT'], 'personal_access_tokens' => ['DELETE']]);
    expect(test()->asOwner()->selectOne("SELECT has_table_privilege('clintra_admin_mint','platform.admin_users','SELECT') AS allowed")->allowed)->toBeFalse();
    expect(test()->asOwner()->selectOne("SELECT has_function_privilege('clintra_admin_app','platform.admin_active_count()','EXECUTE') AS allowed")->allowed)->toBeFalse();
    $acl = test()->asOwner()->select("SELECT a.grantee::regrole::text AS role FROM pg_proc p,LATERAL aclexplode(p.proacl) a WHERE p.oid='platform.admin_active_count()'::regprocedure ORDER BY role");
    expect(array_column($acl, 'role'))->toBe(['clintra_admin_auth', 'clintra_admin_mint']);
    foreach (['organizations', 'locations', 'memberships'] as $table) {
        $policies = test()->asOwner()->select(
            'SELECT policyname,roles::text AS roles,cmd FROM pg_policies WHERE tablename=? AND policyname IN (?,?) ORDER BY policyname',
            [$table, $table.'_admin_mint_read', $table.'_scope']
        );
        expect(collect($policies)->pluck('roles', 'policyname')->all())->toBe([
            $table.'_admin_mint_read' => '{clintra_admin_mint}',
            $table.'_scope' => '{clintra_app,clintra_owner}',
        ]);
        expect(collect($policies)->firstWhere('policyname', $table.'_admin_mint_read')->cmd)->toBe('SELECT');
    }
    $noticePolicies = test()->asOwner()->select("SELECT policyname,roles::text AS roles,cmd FROM pg_policies WHERE tablename='admin_code_notices' ORDER BY policyname");
    expect(collect($noticePolicies)->map(fn ($row) => [$row->policyname, $row->roles, $row->cmd])->all())->toBe([
        ['admin_code_notices_read', '{clintra_app}', 'SELECT'],
        ['admin_code_notices_write', '{clintra_admin_mint}', 'INSERT'],
    ]);
});

test('every non-bypass clintra role is in the reviewed RLS set', function () {
    $roles = test()->asOwner()->select("SELECT rolname FROM pg_roles WHERE left(rolname,8)='clintra_' AND NOT rolbypassrls ORDER BY rolname");
    $actual = array_column($roles, 'rolname');
    $expected = ['clintra_admin_app', 'clintra_admin_auth', 'clintra_admin_mint', 'clintra_admin_provision', 'clintra_app', 'clintra_owner', 'clintra_worker'];
    if (test()->asOwner()->selectOne("SELECT EXISTS(SELECT 1 FROM pg_roles WHERE rolname='clintra_fixtures') AS present")->present
        && test()->asOwner()->selectOne("SELECT rolbypassrls FROM pg_roles WHERE rolname='clintra_fixtures'")->rolbypassrls === false) {
        $expected[] = 'clintra_fixtures';
        sort($expected);
    }
    expect($actual)->toBe($expected);
});

test('clintra_provision is left with exactly provision_organization\'s own footprint after the split', function () {
    $grants = tableGrants('clintra_provision');

    expect($grants->keys()->sort()->values()->all())->toBe([
        'activation_codes', 'audit_log', 'locations', 'memberships',
        'organizations', 'practitioner_locations', 'practitioners',
        'specialty_templates', 'users',
    ]);

    foreach (['organizations', 'locations', 'practitioners', 'practitioner_locations', 'memberships', 'activation_codes'] as $table) {
        expect($grants[$table])->toBe(['INSERT']);
    }
    expect($grants['audit_log'])->toBe(['INSERT']);
    expect($grants['users'])->toBe(['INSERT', 'SELECT']);
    expect($grants['specialty_templates'])->toBe(['SELECT']);

    foreach (['patients', 'visits', 'invoices', 'payments', 'device', 'form_definitions'] as $table) {
        expect($grants->has($table))->toBeFalse("clintra_provision must hold no privileges on {$table}");
    }
});

test('none of the three provisioning roles can SELECT audit_log', function () {
    // 2026_09_12_000010_sequence_backed_audit_seq.php: seq is a Postgres
    // identity column now, so SELECT MAX(seq) is gone from every
    // provisioning function — SELECT on audit_log was the only reason any
    // of the three roles ever had it. This test fails the moment a future
    // migration re-grants it for any other reason without a fresh review.
    foreach (['clintra_provision', 'clintra_mint', 'clintra_register'] as $role) {
        $rows = test()->asOwner()->select(<<<'SQL'
            SELECT privilege_type
            FROM information_schema.role_table_grants
            WHERE grantee = ? AND table_name = 'audit_log'
            ORDER BY privilege_type
        SQL, [$role]);

        expect(collect($rows)->pluck('privilege_type')->all())
            ->toBe(['INSERT'], "{$role} must hold INSERT-only on audit_log, never SELECT/UPDATE/DELETE");
    }
});

test('each of the three roles owns exactly its own function, and only that role plus its intended caller can execute it', function () {
    $rows = $this->asOwner()->select(<<<'SQL'
        SELECT routine_name, grantee, privilege_type
        FROM information_schema.role_routine_grants
        WHERE routine_name IN ('provision_organization', 'mint_activation_code', 'register_device')
        ORDER BY routine_name, grantee
    SQL);

    $executeGrants = collect($rows)->groupBy('routine_name')
        ->map(fn ($rows) => $rows->pluck('grantee')->sort()->values()->all());

    expect($executeGrants['provision_organization'])->toBe(['clintra_admin_provision', 'clintra_owner', 'clintra_provision']);
    expect($executeGrants['mint_activation_code'])->toBe(['clintra_admin_mint', 'clintra_mint', 'clintra_owner']);
    expect($executeGrants['register_device'])->toBe(['clintra_app', 'clintra_register']);

    $owners = $this->asOwner()->select(<<<'SQL'
        SELECT p.proname, r.rolname AS owner
        FROM pg_proc p
        JOIN pg_roles r ON r.oid = p.proowner
        WHERE p.proname IN ('provision_organization', 'mint_activation_code', 'register_device')
    SQL);

    $ownerByName = collect($owners)->pluck('owner', 'proname');
    expect($ownerByName['provision_organization'])->toBe('clintra_provision');
    expect($ownerByName['mint_activation_code'])->toBe('clintra_mint');
    expect($ownerByName['register_device'])->toBe('clintra_register');

    // Re-created whole by text patches since (000073, 000080, 000082): each keeps SECURITY DEFINER and its
    // pinned search_path, without which a caller's schema could shadow the tables it writes.
    foreach (['provision_organization', 'mint_activation_code', 'register_device'] as $name) {
        $definition = $this->asOwner()->selectOne(
            "SELECT p.prosecdef AS security_definer, p.proconfig::text AS config FROM pg_proc p
             WHERE p.proname = ? AND p.pronamespace = 'public'::regnamespace", [$name]);
        expect($definition->security_definer)->toBeTrue($name)
            ->and($definition->config)->toBe('{"search_path=public, pg_temp"}', $name);
    }
});

test('panel doctor state grants stay on the named columns and the panel role cannot read templates', function () {
    $rows = $this->asOwner()->select(<<<'SQL'
        SELECT grantee, table_name, column_name, privilege_type
        FROM information_schema.role_column_grants
        WHERE (grantee='clintra_provision' AND table_name IN ('practitioners','visits'))
           OR (grantee='clintra_admin_stats' AND table_name='organizations' AND column_name='specialty')
        ORDER BY grantee, table_name, column_name, privilege_type
    SQL);
    $actual = collect($rows)->map(fn ($row) => implode(':', (array) $row))->all();
    expect($actual)->toContain('clintra_provision:practitioners:is_active:SELECT')
        ->toContain('clintra_provision:practitioners:is_active:UPDATE')
        ->toContain('clintra_provision:practitioners:rev:SELECT')
        ->toContain('clintra_provision:visits:practitioner_id:SELECT')
        ->toContain('clintra_provision:visits:visit_date:SELECT')
        ->toContain('clintra_provision:visits:status:SELECT')
        ->toContain('clintra_admin_stats:organizations:specialty:SELECT');
    expect($this->asOwner()->selectOne("SELECT count(*) AS total FROM information_schema.role_column_grants WHERE grantee='clintra_admin_provision' AND table_name='specialty_templates'")->total)->toBe(0);
});

test('clintra_staff holds exactly the staff functions column-exact footprint and nothing on clinical data', function () {
    // Whole-table privileges: only the audit_log INSERT every provisioning
    // role holds. Everything else is column-restricted, so it surfaces only
    // in role_column_grants.
    expect(tableGrants('clintra_staff')->all())->toBe(['audit_log' => ['INSERT']]);

    // permissions: the caller's (SELECT) and the new member's (INSERT) —
    // 2026_09_12_000047_add_permissions_to_add_staff_member.php.
    expect(columnGrants('clintra_staff', 'memberships', 'SELECT'))->toBe(['id', 'is_active', 'org_id', 'permissions', 'practitioner_id', 'rev', 'role', 'user_id']);
    expect(columnGrants('clintra_staff', 'memberships', 'INSERT'))->toBe([
        'display_name', 'id', 'is_active', 'location_scope', 'org_id', 'permissions', 'pin_hash', 'pin_salt',
        'practitioner_id', 'practitioner_scope', 'role', 'user_id',
    ]);
    // org_id: add_staff_member finds and creates users inside the caller's organization.
    expect(columnGrants('clintra_staff', 'users', 'SELECT'))->toBe(['id', 'org_id', 'phone']);
    expect(columnGrants('clintra_staff', 'users', 'INSERT'))->toBe(['email', 'full_name', 'id', 'is_active', 'org_id', 'phone']);
    expect(columnGrants('clintra_staff', 'locations', 'SELECT'))->toBe(['id', 'org_id']);
    expect(columnGrants('clintra_staff', 'practitioners', 'SELECT'))->toBe(['id', 'org_id']);
    expect(columnGrants('clintra_staff', 'membership_locations', 'INSERT'))->toBe(['id', 'location_id', 'membership_id']);
    expect(columnGrants('clintra_staff', 'membership_practitioners', 'INSERT'))->toBe(['id', 'membership_id', 'practitioner_id']);
    expect(columnGrants('clintra_staff', 'memberships', 'UPDATE'))->toBe(['practitioner_id']);
    expect(columnGrants('clintra_staff', 'sync_ledger', 'INSERT'))->toBe([
        'actor_membership_id', 'applied_at', 'client_created_at', 'device_id', 'entity', 'entity_id', 'op_id', 'org_id', 'rev',
    ]);

    // The complete list of (table, privilege) pairs at column level — any
    // grant not named above is a hole by definition.
    $rows = $this->asOwner()->select(<<<'SQL'
        SELECT DISTINCT table_name, privilege_type
        FROM information_schema.role_column_grants
        WHERE grantee = 'clintra_staff' AND table_name <> 'audit_log'
        ORDER BY table_name, privilege_type
    SQL);
    expect(collect($rows)->map(fn ($row) => "{$row->table_name}:{$row->privilege_type}")->all())->toBe([
        'locations:SELECT',
        'membership_locations:INSERT',
        'membership_practitioners:INSERT',
        'memberships:INSERT',
        'memberships:SELECT',
        'memberships:UPDATE',
        'practitioners:SELECT',
        'sync_ledger:INSERT',
        'users:INSERT',
        'users:SELECT',
    ]);

    // The link function updates only memberships.practitioner_id; no DELETE.
    $writes = $this->asOwner()->select(<<<'SQL'
        SELECT table_name FROM information_schema.role_column_grants
        WHERE grantee = 'clintra_staff' AND privilege_type IN ('UPDATE', 'DELETE')
        UNION
        SELECT table_name FROM information_schema.role_table_grants
        WHERE grantee = 'clintra_staff' AND privilege_type IN ('UPDATE', 'DELETE', 'TRUNCATE')
    SQL);
    expect(collect($writes)->pluck('table_name')->all())->toBe(['memberships']);

    $mustNeverAppear = [
        'patients', 'visits', 'invoices', 'payments', 'organizations', 'device',
        'activation_codes', 'practitioner_locations', 'specialty_templates', 'form_definitions',
    ];
    foreach ($mustNeverAppear as $table) {
        $any = $this->asOwner()->select(<<<'SQL'
            SELECT 1 FROM information_schema.role_column_grants WHERE grantee = 'clintra_staff' AND table_name = ?
            UNION ALL
            SELECT 1 FROM information_schema.role_table_grants WHERE grantee = 'clintra_staff' AND table_name = ?
        SQL, [$table, $table]);
        expect($any)->toBe([], "clintra_staff must hold no privileges on {$table}");
    }
});

test('clintra_staff owns add_staff_member, and only clintra_app can call it', function () {
    $rows = $this->asOwner()->select(<<<'SQL'
        SELECT grantee FROM information_schema.role_routine_grants
        WHERE routine_name = 'add_staff_member' AND privilege_type = 'EXECUTE'
        ORDER BY grantee
    SQL);
    expect(collect($rows)->pluck('grantee')->all())->toBe(['clintra_app', 'clintra_staff']);

    $function = $this->asOwner()->selectOne(<<<'SQL'
        SELECT r.rolname AS owner, p.prosecdef AS security_definer, p.proconfig AS config
        FROM pg_proc p JOIN pg_roles r ON r.oid = p.proowner
        WHERE p.proname = 'add_staff_member'
    SQL);
    expect($function->owner)->toBe('clintra_staff');
    expect($function->security_definer)->toBeTrue();
    expect($function->config)->toBe('{"search_path=public, pg_temp"}');

    $role = $this->asOwner()->selectOne(<<<'SQL'
        SELECT rolcanlogin, rolsuper, rolcreatedb, rolcreaterole, rolbypassrls
        FROM pg_roles WHERE rolname = 'clintra_staff'
    SQL);
    expect((array) $role)->toBe([
        'rolcanlogin' => false, 'rolsuper' => false, 'rolcreatedb' => false, 'rolcreaterole' => false, 'rolbypassrls' => true,
    ]);
});

test('clintra_auth holds exactly the auth functions\' column-exact footprint and nothing on clinical or financial data', function () {
    // Whole-table privileges: the two tables only its functions read and
    // write, member_credentials' INSERT, and the audit_log INSERT every
    // function-owning role holds. Everything else is column-restricted.
    expect(tableGrants('clintra_auth')->all())->toBe([
        'audit_log' => ['INSERT'],
        'login_attempts' => ['INSERT', 'SELECT'],
        'member_credentials' => ['INSERT'],
        'member_passwords' => ['INSERT', 'SELECT'],
    ]);

    expect(columnGrants('clintra_auth', 'memberships', 'SELECT'))->toBe([
        'display_name', 'id', 'is_active', 'org_id', 'permissions', 'pin_hash', 'pin_salt', 'rev', 'role', 'user_id', 'username',
    ]);
    expect(columnGrants('clintra_auth', 'memberships', 'UPDATE'))->toBe(['permissions', 'pin_hash', 'pin_salt', 'username']);
    expect(columnGrants('clintra_auth', 'member_passwords', 'UPDATE'))->toBe(['must_change', 'password_hash', 'set_at', 'set_by_membership_id']);
    expect(columnGrants('clintra_auth', 'member_credentials', 'SELECT'))->toBe(['created_at', 'device_id', 'id', 'membership_id', 'org_id', 'revoked_at']);
    expect(columnGrants('clintra_auth', 'member_credentials', 'UPDATE'))->toBe(['last_used_at', 'revoke_reason', 'revoked_at', 'revoked_by_membership_id']);
    expect(columnGrants('clintra_auth', 'device', 'SELECT'))->toBe(['id', 'kind', 'org_id', 'public_key', 'revoked_at']);
    expect(columnGrants('clintra_auth', 'device', 'UPDATE'))->toBe(['public_key', 'public_key_bound_at']);
    expect(columnGrants('clintra_auth', 'login_attempts', 'UPDATE'))->toBe(['consumed_at', 'succeeded']);
    expect(columnGrants('clintra_auth', 'activation_codes', 'SELECT'))->toBe(['code_hash', 'created_at', 'expires_at', 'id', 'org_id', 'purpose', 'used_at', 'used_by_device_id']);
    expect(columnGrants('clintra_auth', 'activation_codes', 'UPDATE'))->toBe(['used_at', 'used_by_device_id']);
    expect(columnGrants('clintra_auth', 'users', 'SELECT'))->toBe(['id', 'phone']);
    expect(columnGrants('clintra_auth', 'organizations', 'SELECT'))->toBe(['disabled_at', 'id', 'identity_enforced_at']);
    expect(columnGrants('clintra_auth', 'organizations', 'UPDATE'))->toBe(['identity_enforced_at']);
    expect(columnGrants('clintra_auth', 'audit_log', 'SELECT'))->toBe(['after', 'at', 'entity', 'org_id']);
    expect(columnGrants('clintra_auth', 'sync_ledger', 'INSERT'))->toBe([
        'actor_membership_id', 'applied_at', 'client_created_at', 'device_id', 'entity', 'entity_id', 'op_id', 'org_id', 'rev',
    ]);

    // The complete list of (table, privilege) pairs at column level — any
    // grant not named above is a hole by definition. (A whole-table grant
    // also lists every column here, hence the four tables above.)
    $rows = $this->asOwner()->select(<<<'SQL'
        SELECT DISTINCT table_name, privilege_type
        FROM information_schema.role_column_grants
        WHERE grantee = 'clintra_auth'
        ORDER BY table_name, privilege_type
    SQL);
    expect(collect($rows)->map(fn ($row) => "{$row->table_name}:{$row->privilege_type}")->all())->toBe([
        'activation_codes:SELECT', 'activation_codes:UPDATE',
        'audit_log:INSERT', 'audit_log:SELECT',
        'device:SELECT', 'device:UPDATE',
        'login_attempts:INSERT', 'login_attempts:SELECT', 'login_attempts:UPDATE',
        'member_credentials:INSERT', 'member_credentials:SELECT', 'member_credentials:UPDATE',
        'member_passwords:INSERT', 'member_passwords:SELECT', 'member_passwords:UPDATE',
        'memberships:SELECT', 'memberships:UPDATE',
        'organizations:SELECT', 'organizations:UPDATE',
        'sync_ledger:INSERT',
        'users:SELECT',
    ]);

    // Nothing at all on clinical or financial tables or on device audit.
    $mustNeverAppear = [
        'patients', 'visits', 'visit_form_data', 'visit_form_revisions', 'prescriptions', 'prescription_items',
        'care_plans', 'care_plan_items', 'messages', 'message_templates', 'day_state', 'schedules', 'schedule_exceptions',
        'invoices', 'invoice_items', 'payments', 'cash_close', 'services', 'service_price_overrides',
        'practitioners', 'locations', 'membership_locations', 'membership_practitioners',
        'device_audit_log', 'specialty_templates', 'form_definitions', 'personal_access_tokens',
    ];
    foreach ($mustNeverAppear as $table) {
        $any = $this->asOwner()->select(<<<'SQL'
            SELECT 1 FROM information_schema.role_column_grants WHERE grantee = 'clintra_auth' AND table_name = ?
            UNION ALL
            SELECT 1 FROM information_schema.role_table_grants WHERE grantee = 'clintra_auth' AND table_name = ?
        SQL, [$table, $table]);
        expect($any)->toBe([], "clintra_auth must hold no privileges on {$table}");
    }

    $role = $this->asOwner()->selectOne(<<<'SQL'
        SELECT rolcanlogin, rolsuper, rolcreatedb, rolcreaterole, rolbypassrls
        FROM pg_roles WHERE rolname = 'clintra_auth'
    SQL);
    expect((array) $role)->toBe([
        'rolcanlogin' => false, 'rolsuper' => false, 'rolcreatedb' => false, 'rolcreaterole' => false, 'rolbypassrls' => true,
    ]);
});

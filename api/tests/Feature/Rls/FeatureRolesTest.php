<?php

use Illuminate\Support\Facades\DB;

/**
 * The four roles of phases 2 and 4 (api/scripts/provision-feature-roles.sql,
 * docs/design-phase-2-4.md's "Database roles"): three function owners and
 * the worker's login. Each later migration that gives one of them a function
 * or a grant extends the expectations below; nothing else may.
 */
const FEATURE_FUNCTION_ROLES = ['clintra_admin_features', 'clintra_forms', 'clintra_jobs'];

/** @return list<string> */
function featureRoleFunctions(string $role): array
{
    return array_column(test()->asOwner()->select(<<<'SQL'
        SELECT n.nspname||'.'||p.proname AS name FROM pg_proc p
        JOIN pg_namespace n ON n.oid=p.pronamespace JOIN pg_roles r ON r.oid=p.proowner
        WHERE r.rolname=? ORDER BY 1
    SQL, [$role]), 'name');
}

/** @return list<string> every table or column privilege the role holds, as "table:PRIVILEGE" or "table.column:PRIVILEGE" */
function featureRolePrivileges(string $role): array
{
    $tables = test()->asOwner()->select(<<<'SQL'
        SELECT table_schema||'.'||table_name||':'||privilege_type AS grant FROM information_schema.role_table_grants
        WHERE grantee=? ORDER BY 1
    SQL, [$role]);
    $columns = test()->asOwner()->select(<<<'SQL'
        SELECT table_schema||'.'||table_name||'.'||column_name||':'||privilege_type AS grant FROM information_schema.role_column_grants
        WHERE grantee=? ORDER BY 1
    SQL, [$role]);

    return array_merge(array_column($tables, 'grant'), array_column($columns, 'grant'));
}

test('the three function roles are NOLOGIN BYPASSRLS roles whose only member is the migration owner', function () {
    $rows = $this->asOwner()->select(<<<'SQL'
        SELECT rolname,rolcanlogin,rolsuper,rolcreatedb,rolcreaterole,rolreplication,rolbypassrls,rolinherit,
               pg_has_role('clintra_owner',oid,'MEMBER') AS member
        FROM pg_roles WHERE rolname = ANY(?::text[]) ORDER BY rolname
    SQL, ['{'.implode(',', FEATURE_FUNCTION_ROLES).'}']);

    expect(array_column($rows, 'rolname'))->toBe(FEATURE_FUNCTION_ROLES);
    foreach ($rows as $role) {
        expect([$role->rolcanlogin, $role->rolsuper, $role->rolcreatedb, $role->rolcreaterole, $role->rolreplication])
            ->toBe([false, false, false, false, false], $role->rolname)
            ->and($role->rolbypassrls)->toBeTrue()
            ->and($role->rolinherit)->toBeTrue()
            ->and($role->member)->toBeTrue();
        $members = array_column($this->asOwner()->select(
            'SELECT r.rolname FROM pg_auth_members m JOIN pg_roles r ON r.oid = m.member WHERE m.roleid = ?::regrole ORDER BY 1',
            [$role->rolname],
        ), 'rolname');
        expect($members)->toBe(['clintra_owner'], $role->rolname);
    }
});

test('the worker logs in without bypass, inherits nothing, belongs to nothing and logs no parameters', function () {
    $role = $this->asOwner()->selectOne(<<<'SQL'
        SELECT rolcanlogin,rolsuper,rolcreatedb,rolcreaterole,rolreplication,rolbypassrls,rolinherit,rolconfig::text AS config
        FROM pg_roles WHERE rolname='clintra_worker'
    SQL);

    expect($role)->not->toBeNull()
        ->and([$role->rolcanlogin, $role->rolsuper, $role->rolcreatedb, $role->rolcreaterole, $role->rolreplication, $role->rolbypassrls, $role->rolinherit])
        ->toBe([true, false, false, false, false, false, false])
        ->and($role->config)->toBe('{log_parameter_max_length=0,log_parameter_max_length_on_error=0}');
    expect($this->asOwner()->select(
        "SELECT 1 FROM pg_auth_members WHERE member='clintra_worker'::regrole OR roleid='clintra_worker'::regrole"
    ))->toBe([]);
    expect(DB::connection('pgsql_worker')->selectOne('SELECT current_user AS name')->name)->toBe('clintra_worker');
});

test('the worker can execute no function yet and holds no table or column privilege', function () {
    $reachable = $this->asOwner()->select(<<<'SQL'
        SELECT n.nspname||'.'||p.proname AS name FROM pg_proc p JOIN pg_namespace n ON n.oid=p.pronamespace
        WHERE n.nspname NOT IN ('pg_catalog','information_schema')
          AND has_schema_privilege('clintra_worker',n.oid,'USAGE')
          AND has_function_privilege('clintra_worker',p.oid,'EXECUTE') ORDER BY 1
    SQL);
    expect(array_column($reachable, 'name'))->toBe([]);

    $tables = $this->asOwner()->select(<<<'SQL'
        SELECT n.nspname||'.'||c.relname AS name FROM pg_class c JOIN pg_namespace n ON n.oid=c.relnamespace
        WHERE n.nspname IN ('public','platform','platform_crypto') AND c.relkind IN ('r','p','v','m','f')
          AND (has_table_privilege('clintra_worker',c.oid,'SELECT,INSERT,UPDATE,DELETE,TRUNCATE,REFERENCES,TRIGGER')
               OR has_any_column_privilege('clintra_worker',c.oid,'SELECT,INSERT,UPDATE,REFERENCES'))
    SQL);
    expect($tables)->toBe([]);
    $sequences = $this->asOwner()->select(<<<'SQL'
        SELECT n.nspname||'.'||c.relname AS name FROM pg_class c JOIN pg_namespace n ON n.oid=c.relnamespace
        WHERE n.nspname IN ('public','platform','platform_crypto')
          -- CASE: the planner may evaluate the privilege before the relkind filter.
          AND CASE WHEN c.relkind = 'S' THEN has_sequence_privilege('clintra_worker',c.oid,'USAGE,SELECT,UPDATE') ELSE false END
    SQL);
    expect($sequences)->toBe([]);
    expect(featureRolePrivileges('clintra_worker'))->toBe([]);
});

test('the function roles own no function and hold no table, column or other function until a migration gives them one', function () {
    foreach (FEATURE_FUNCTION_ROLES as $role) {
        expect(featureRoleFunctions($role))->toBe([], $role);
        expect(featureRolePrivileges($role))->toBe([], $role);
        $executable = $this->asOwner()->select(<<<'SQL'
            SELECT n.nspname||'.'||p.proname AS name FROM pg_proc p JOIN pg_namespace n ON n.oid=p.pronamespace
            WHERE n.nspname NOT IN ('pg_catalog','information_schema') AND p.proowner <> ?::regrole
              AND has_schema_privilege(?, n.oid, 'USAGE') AND has_function_privilege(?, p.oid, 'EXECUTE') ORDER BY 1
        SQL, [$role, $role, $role]);
        expect(array_column($executable, 'name'))->toBe([], $role);
    }
});

test('none of the four roles may create objects in a schema or the database', function () {
    foreach ([...FEATURE_FUNCTION_ROLES, 'clintra_worker'] as $role) {
        $schemas = $this->asOwner()->select(<<<'SQL'
            SELECT nspname FROM pg_namespace
            WHERE nspname NOT IN ('pg_catalog','information_schema','pg_toast') AND nspname NOT LIKE 'pg_temp_%'
              AND nspname NOT LIKE 'pg_toast_temp_%' AND has_schema_privilege(?, oid, 'CREATE') ORDER BY 1
        SQL, [$role]);
        expect(array_column($schemas, 'nspname'))->toBe([], $role);
        expect($this->asOwner()->selectOne("SELECT has_database_privilege(?, current_database(), 'CREATE') AS allowed", [$role])->allowed)
            ->toBeFalse($role);
    }
});

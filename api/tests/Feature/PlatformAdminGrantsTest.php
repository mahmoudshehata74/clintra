<?php

use Illuminate\Database\QueryException;
use Tests\Support\PlatformAdminHarness;

uses(PlatformAdminHarness::class);
afterEach(function () {
    $this->endPlatformFixtures();
});

// clintra_admin_features (phases 2 and 4) is a tenth clintra_admin_* role, outside design 6.1:
// tests/Feature/Rls/FeatureRolesTest.php pins its attributes and its one member.
test('the nine admin roles match design 6.1 and only the eight function roles belong to the migration owner', function () {
    $rows = $this->asOwner()->select("SELECT rolname,rolcanlogin,rolsuper,rolcreatedb,rolcreaterole,rolreplication,rolbypassrls,rolinherit,rolconfig::text AS config,pg_has_role('clintra_owner',oid,'MEMBER') AS member FROM pg_roles WHERE (rolname LIKE 'clintra_admin_%' AND rolname<>'clintra_admin_features') OR rolname='clintra_support' ORDER BY rolname");
    expect($rows)->toHaveCount(9);
    $bypass = ['clintra_admin_device', 'clintra_admin_org', 'clintra_admin_stats', 'clintra_admin_support', 'clintra_support'];
    foreach ($rows as $role) {
        $login = $role->rolname === 'clintra_admin_app';
        expect($role->rolcanlogin)->toBe($login)->and($role->rolsuper)->toBeFalse()
            ->and($role->rolcreatedb)->toBeFalse()->and($role->rolcreaterole)->toBeFalse()
            ->and($role->rolreplication)->toBeFalse()->and($role->rolbypassrls)->toBe(in_array($role->rolname, $bypass, true))
            ->and($role->rolinherit)->toBe(! $login)->and($role->member)->toBe(! $login);
        if ($login) {
            expect($role->config)->toBe('{log_parameter_max_length=0,log_parameter_max_length_on_error=0}');
        }
    }
    expect($this->asOwner()->select("SELECT 1 FROM pg_auth_members WHERE roleid='clintra_admin_app'::regrole OR member='clintra_app'::regrole"))->toBe([]);
});

test('the panel can reach exactly its B6a functions and no table or column', function () {
    expect($this->panel()->selectOne('SELECT current_user AS name')->name)->toBe('clintra_admin_app');
    $reachable = $this->asOwner()->select(<<<'SQL'
        SELECT n.nspname||'.'||p.proname AS name FROM pg_proc p JOIN pg_namespace n ON n.oid=p.pronamespace
        WHERE n.nspname NOT IN ('pg_catalog','information_schema')
          AND has_schema_privilege('clintra_admin_app',n.oid,'USAGE')
          AND has_function_privilege('clintra_admin_app',p.oid,'EXECUTE') ORDER BY name
    SQL);
    expect(array_column($reachable, 'name'))->toBe([
        'platform.admin_add_practitioner', 'platform.admin_admin_list', 'platform.admin_approve_admin',
        'platform.admin_approve_code', 'platform.admin_change_password', 'platform.admin_create_admin',
        'platform.admin_encrypt_totp_seeds', 'platform.admin_enrolment_begin', 'platform.admin_enrolment_complete', 'platform.admin_log_page', 'platform.admin_log_refusal', 'platform.admin_login', 'platform.admin_logout',
        'platform.admin_open_support_session',
        'platform.admin_org_approvals', 'platform.admin_org_attachment_usage', 'platform.admin_org_detail', 'platform.admin_org_devices', 'platform.admin_org_figures', 'platform.admin_org_list', 'platform.admin_org_message_usage', 'platform.admin_org_names',
        'platform.admin_org_review_usage',
        'platform.admin_provision_organization', 'platform.admin_request_code', 'platform.admin_revoke_device', 'platform.admin_set_message_settings',
        'platform.admin_set_org_disabled', 'platform.admin_set_practitioner_active', 'platform.admin_set_review_settings', 'platform.admin_totp_key_check', 'platform.admin_whoami',
    ]);
    $tables = $this->asOwner()->select(<<<'SQL'
        SELECT n.nspname,c.relname FROM pg_class c JOIN pg_namespace n ON n.oid=c.relnamespace
        WHERE n.nspname IN ('public','platform','platform_crypto') AND c.relkind IN ('r','p','v','m','f')
          AND (has_table_privilege('clintra_admin_app',c.oid,'SELECT,INSERT,UPDATE,DELETE,TRUNCATE,REFERENCES,TRIGGER')
               OR has_any_column_privilege('clintra_admin_app',c.oid,'SELECT,INSERT,UPDATE,REFERENCES'))
    SQL);
    expect($tables)->toBe([]);
    foreach (['admin_users', 'admin_log'] as $table) {
        expect(fn () => $this->panel()->select('SELECT * FROM platform.'.$table))->toThrow(QueryException::class);
    }
});

test('no public or platform function exposes PUBLIC EXECUTE and crypto is schema gated', function () {
    $leaks = $this->asOwner()->select(<<<'SQL'
        SELECT n.nspname,p.proname FROM pg_proc p JOIN pg_namespace n ON n.oid=p.pronamespace
        WHERE n.nspname IN ('public','platform','platform_crypto')
          AND EXISTS(SELECT 1 FROM aclexplode(coalesce(p.proacl,acldefault('f',p.proowner))) a
                     WHERE a.grantee=0 AND a.privilege_type='EXECUTE')
          AND (n.nspname IN ('public','platform') OR EXISTS(
              SELECT 1 FROM aclexplode(coalesce(n.nspacl,acldefault('n',n.nspowner))) a
              WHERE a.grantee=0 AND a.privilege_type='USAGE'))
    SQL);
    expect($leaks)->toBe([]);
    foreach (['admin_add_practitioner(uuid,text,jsonb,uuid)', 'admin_org_figures(uuid,date,date,uuid)', 'admin_org_detail(uuid,uuid)', 'admin_org_names(uuid,uuid[])', 'admin_org_list(uuid)',
        'admin_org_devices(uuid,uuid)', 'admin_org_approvals(uuid,uuid)', 'admin_revoke_device(uuid,text,uuid,uuid,uuid)',
        'admin_request_code(uuid,text,jsonb,uuid)', 'admin_approve_code(uuid,text,uuid,uuid,text,uuid)', 'admin_active_count()',
        'admin_display_name(uuid)', 'admin_open_support_session(uuid,text,jsonb,uuid)'] as $signature) {
        expect($this->asOwner()->selectOne("SELECT NOT EXISTS(SELECT 1 FROM pg_proc p,LATERAL aclexplode(p.proacl) a WHERE p.oid=?::regprocedure AND a.grantee=0 AND a.privilege_type='EXECUTE') AS guarded", ['platform.'.$signature])->guarded)->toBeTrue();
    }
    $grants = $this->asOwner()->select(<<<'SQL'
        SELECT r.rolname,a.privilege_type FROM pg_namespace n,
        LATERAL aclexplode(n.nspacl) a JOIN pg_roles r ON r.oid=a.grantee
        WHERE n.nspname='platform_crypto' AND r.rolname<>'clintra_owner' ORDER BY 1,2
    SQL);
    expect(array_map(fn ($r) => $r->rolname.':'.$r->privilege_type, $grants))->toBe(['clintra_admin_auth:USAGE']);
    expect(fn () => $this->panel()->select("SELECT platform_crypto.crypt('value','salt')"))->toThrow(QueryException::class);
    $foreignObjects = $this->asOwner()->select(<<<'SQL'
        SELECT p.proname FROM pg_proc p JOIN pg_namespace n ON n.oid=p.pronamespace
        WHERE n.nspname='platform_crypto' AND NOT EXISTS (
            SELECT 1 FROM pg_depend d JOIN pg_extension e ON e.oid=d.refobjid
            WHERE d.classid='pg_proc'::regclass AND d.objid=p.oid AND d.deptype='e' AND e.extname='pgcrypto')
    SQL);
    expect($foreignObjects)->toBe([]);
});

test('every auth function has the exact owner security settings and EXECUTE callers of 6.5', function () {
    $actions = ['clintra_admin_device', 'clintra_admin_features', 'clintra_admin_mint', 'clintra_admin_org', 'clintra_admin_provision', 'clintra_admin_stats', 'clintra_admin_support'];
    $expected = [
        'admin_whoami' => ['clintra_admin_app'], 'admin_log_page' => ['clintra_admin_app'],
        'totp_at' => [], 'admin_login' => ['clintra_admin_app'], 'admin_logout' => ['clintra_admin_app'],
        'admin_change_password' => ['clintra_admin_app'], 'admin_log_refusal' => ['clintra_admin_app'],
        'admin_log_cli' => ['clintra_admin_org', 'clintra_owner'], 'admin_session_actor' => $actions, 'admin_log_write' => $actions,
        'admin_session_state' => [], 'admin_step_up' => [],
        'totp_key' => [], 'totp_seed' => [], 'totp_encrypt' => ['clintra_owner'],
        'admin_encrypt_totp_seeds' => ['clintra_admin_app'], 'admin_totp_key_check' => ['clintra_admin_app'],
        'admin_rotate_totp_key' => ['clintra_owner'], 'admin_email_free' => [], 'admin_create_pending' => [],
        'admin_create_admin' => ['clintra_admin_app'], 'admin_approve_admin' => ['clintra_admin_app'],
        'admin_admin_list' => ['clintra_admin_app'], 'admin_enrolment_link_state' => [],
        'admin_enrolment_begin' => ['clintra_admin_app'], 'admin_enrolment_complete' => ['clintra_admin_app'],
    ];
    foreach ($expected as $function => $callers) {
        $row = $this->asOwner()->selectOne(<<<'SQL'
            SELECT p.oid,r.rolname,p.prosecdef,p.proconfig::text AS config
            FROM pg_proc p JOIN pg_roles r ON r.oid=p.proowner JOIN pg_namespace n ON n.oid=p.pronamespace
            WHERE n.nspname='platform' AND p.proname=?
        SQL, [$function]);
        expect($row->rolname)->toBe('clintra_admin_auth')->and($row->prosecdef)->toBeTrue()
            ->and($row->config)->toBe('{"search_path=public, platform, pg_temp"}');
        $acl = $this->asOwner()->select("SELECT r.rolname FROM pg_proc p,LATERAL aclexplode(p.proacl) a JOIN pg_roles r ON r.oid=a.grantee WHERE p.oid=? AND a.privilege_type='EXECUTE' ORDER BY r.rolname", [$row->oid]);
        $callers[] = 'clintra_admin_auth';
        sort($callers);
        expect(array_column($acl, 'rolname'))->toBe($callers);
    }
    foreach (['admin_session_actor' => 'uuid,text,boolean', 'admin_log_write' => 'uuid,uuid,text,uuid,uuid,boolean,text,jsonb,inet,text'] as $name => $signature) {
        expect($this->asOwner()->selectOne("SELECT has_function_privilege('clintra_admin_app',?,'EXECUTE') AS allowed", ['platform.'.$name.'('.$signature.')'])->allowed)->toBeFalse();
    }
});

test('the auth role has column-exact grants and unused action roles have no table grants', function () {
    $expected = [
        'admin_users:SELECT' => ['approved_by', 'created_at', 'created_by', 'created_via', 'email', 'id', 'is_active', 'last_login_at', 'last_totp_step', 'must_change_password', 'name', 'password_hash', 'totp_secret', 'totp_secret_enc'],
        // A pending admin is inserted without a password or seed; enrolment and the seed encryption fill them.
        'admin_users:INSERT' => ['approved_by', 'created_by', 'created_via', 'email', 'id', 'must_change_password', 'name'],
        'admin_users:UPDATE' => ['approved_by', 'created_at', 'created_by', 'last_login_at', 'last_totp_step', 'must_change_password', 'name', 'password_hash', 'totp_secret', 'totp_secret_enc'],
        'admin_recovery_codes:SELECT' => ['admin_user_id', 'code_hash', 'id', 'used_at'],
        'admin_recovery_codes:INSERT' => ['admin_user_id', 'code_hash', 'id', 'used_at'],
        'admin_create_requests:SELECT' => ['admin_user_id', 'approved_at', 'approved_by', 'email', 'expires_at', 'id', 'name', 'requested_at', 'requested_by'],
        'admin_create_requests:INSERT' => ['admin_user_id', 'approved_at', 'approved_by', 'email', 'expires_at', 'id', 'name', 'requested_at', 'requested_by'],
        'admin_create_requests:UPDATE' => ['admin_user_id', 'approved_at', 'approved_by'],
        'admin_enrolments:SELECT' => ['admin_user_id', 'created_at', 'expires_at', 'failed_attempts', 'id', 'token_hash', 'totp_secret_enc', 'used_at'],
        'admin_enrolments:INSERT' => ['admin_user_id', 'created_at', 'expires_at', 'failed_attempts', 'id', 'token_hash', 'totp_secret_enc', 'used_at'],
        'admin_enrolments:UPDATE' => ['expires_at', 'failed_attempts', 'totp_secret_enc', 'used_at'],
        'admin_recovery_codes:UPDATE' => ['used_at'],
        'admin_sessions:SELECT' => ['admin_user_id', 'created_at', 'ended_at', 'expires_at', 'id', 'ip', 'last_seen_at', 'user_agent'],
        'admin_sessions:INSERT' => ['admin_user_id', 'created_at', 'ended_at', 'expires_at', 'id', 'ip', 'last_seen_at', 'user_agent'],
        'admin_sessions:UPDATE' => ['ended_at', 'last_seen_at'],
        'admin_log:SELECT' => ['action', 'admin_user_id', 'at', 'detail', 'id', 'ip', 'org_id', 'reason', 'seq', 'succeeded', 'target_id', 'user_agent'],
        'admin_log:INSERT' => ['action', 'admin_user_id', 'at', 'detail', 'id', 'ip', 'org_id', 'reason', 'seq', 'succeeded', 'target_id', 'user_agent'],
    ];
    $actual = [];
    foreach ($this->asOwner()->select("SELECT table_name,privilege_type,column_name FROM information_schema.role_column_grants WHERE grantee='clintra_admin_auth' ORDER BY table_name,privilege_type,column_name") as $row) {
        $actual[$row->table_name.':'.$row->privilege_type][] = $row->column_name;
    }
    ksort($expected);
    ksort($actual);
    expect($actual)->toBe($expected);
    $tableGrants = $this->asOwner()->select("SELECT table_name,privilege_type FROM information_schema.role_table_grants WHERE grantee='clintra_admin_auth' ORDER BY 1,2");
    expect(array_map(fn ($r) => $r->table_name.':'.$r->privilege_type, $tableGrants))->toBe([
        'admin_create_requests:INSERT', 'admin_create_requests:SELECT', 'admin_enrolments:INSERT', 'admin_enrolments:SELECT',
        'admin_log:INSERT', 'admin_log:SELECT', 'admin_recovery_codes:INSERT', 'admin_recovery_codes:SELECT', 'admin_sessions:INSERT', 'admin_sessions:SELECT', 'admin_users:SELECT',
    ]);
    foreach (['clintra_admin_app'] as $role) {
        expect($this->asOwner()->select('SELECT 1 FROM information_schema.role_column_grants WHERE grantee=?', [$role]))->toBe([]);
        expect($this->asOwner()->select('SELECT 1 FROM information_schema.role_table_grants WHERE grantee=?', [$role]))->toBe([]);
    }
    $provision = $this->asOwner()->select("SELECT table_name,column_name FROM information_schema.role_column_grants WHERE grantee='clintra_admin_provision' ORDER BY 1,2");
    expect(array_map(fn ($r) => $r->table_name.'.'.$r->column_name, $provision))
        ->toBe(['admin_sessions.id', 'admin_sessions.ip', 'admin_sessions.user_agent']);
});

test('B6a support role grants are column exact and keep clinical tables closed', function () {
    $expectedColumns = [
        'clintra_admin_support' => [
            'activation_codes:SELECT' => ['code_hash', 'created_by_membership_id', 'expires_at', 'id', 'include_clinical', 'location_id', 'org_id', 'purpose', 'support_hours', 'used_at'],
            'activation_codes:UPDATE' => ['used_at', 'used_by_device_id'],
            'admin_sessions:SELECT' => ['id', 'ip', 'user_agent'],
            'device:SELECT' => ['expires_at', 'id', 'kind', 'org_id', 'revoked_at'],
            'memberships:SELECT' => ['id', 'is_active', 'org_id', 'role'],
            'organizations:SELECT' => ['disabled_at', 'id'],
            'support_exchanges:SELECT' => ['exchange_hash'],
        ],
        'clintra_support' => [
            'activation_codes:SELECT' => ['code_hash', 'id'],
            'device:SELECT' => ['expires_at', 'id', 'include_clinical', 'kind', 'location_id', 'membership_id', 'org_id', 'public_key', 'revoked_at', 'support_admin_name'],
            'device:UPDATE' => ['public_key', 'public_key_bound_at', 'revoked_at'],
            'locations:SELECT' => ['id', 'org_id'],
            'memberships:SELECT' => ['id', 'is_active', 'org_id', 'role'],
            'organizations:SELECT' => ['disabled_at', 'id'],
            'personal_access_tokens:SELECT' => ['tokenable_id', 'tokenable_type'],
            'support_exchanges:UPDATE' => ['used_at'],
        ],
    ];
    $expectedTables = [
        'clintra_admin_support' => ['audit_log:INSERT', 'device:INSERT', 'support_exchanges:INSERT'],
        'clintra_support' => ['activation_codes:INSERT', 'audit_log:INSERT', 'personal_access_tokens:DELETE', 'support_exchanges:SELECT'],
    ];
    foreach ($expectedColumns as $role => $expected) {
        $rows = $this->asOwner()->select(<<<'SQL'
            SELECT c.relname AS table_name,a.attname AS column_name,x.privilege_type
            FROM pg_attribute a JOIN pg_class c ON c.oid=a.attrelid
            JOIN pg_namespace n ON n.oid=c.relnamespace
            CROSS JOIN LATERAL aclexplode(a.attacl) x JOIN pg_roles r ON r.oid=x.grantee
            WHERE n.nspname IN ('public','platform') AND r.rolname=? AND a.attnum>0
            ORDER BY c.relname,x.privilege_type,a.attname
        SQL, [$role]);
        $actual = [];
        foreach ($rows as $row) {
            $actual[$row->table_name.':'.$row->privilege_type][] = $row->column_name;
        }
        ksort($actual);
        ksort($expected);
        expect($actual)->toBe($expected);

        $tableRows = $this->asOwner()->select('SELECT table_name,privilege_type FROM information_schema.role_table_grants WHERE grantee=? ORDER BY table_name,privilege_type', [$role]);
        expect(array_map(fn ($row) => $row->table_name.':'.$row->privilege_type, $tableRows))->toBe($expectedTables[$role]);
    }

    foreach (['clintra_admin_support', 'clintra_support'] as $role) {
        foreach (['patients', 'users', 'visit_form_data', 'prescriptions', 'prescription_items',
            'messages', 'message_templates', 'care_plans', 'care_plan_items', 'device_audit_log'] as $table) {
            $access = $this->asOwner()->selectOne('SELECT has_table_privilege(?, ?, ?)',
                [$role, $table, 'SELECT,INSERT,UPDATE,DELETE']);
            expect((array) $access)->toBe(['has_table_privilege' => false]);
            $columns = $this->asOwner()->selectOne('SELECT has_any_column_privilege(?, ?, ?)',
                [$role, $table, 'SELECT,INSERT,UPDATE']);
            expect((array) $columns)->toBe(['has_any_column_privilege' => false]);
        }
        expect($this->asOwner()->selectOne('SELECT has_table_privilege(?, ?, ?) AS allowed',
            [$role, 'audit_log', 'SELECT'])->allowed)->toBeFalse();
    }

    expect($this->asOwner()->selectOne('SELECT has_function_privilege(?, ?, ?) AS allowed',
        ['clintra_admin_app', 'platform.admin_display_name(uuid)', 'EXECUTE'])->allowed)->toBeFalse();
    expect($this->asOwner()->selectOne(<<<'SQL'
        SELECT EXISTS(SELECT 1 FROM pg_proc p,LATERAL aclexplode(p.proacl) a
            WHERE p.oid='platform.admin_display_name(uuid)'::regprocedure AND a.grantee=0) AS allowed
    SQL)->allowed)->toBeFalse();
    expect($this->asOwner()->selectOne('SELECT has_function_privilege(?, ?, ?) AS allowed',
        ['clintra_admin_support', 'platform.admin_display_name(uuid)', 'EXECUTE'])->allowed)->toBeTrue();
});

<?php

use Illuminate\Support\Facades\DB;

/**
 * The five roles of phases 2 and 4 (api/scripts/provision-feature-roles.sql,
 * docs/design-phase-2-4.md's "Database roles"): four function owners and
 * the worker's login. Each later migration that gives one of them a function
 * or a grant extends the expectations below; nothing else may.
 */
const FEATURE_FUNCTION_ROLES = ['clintra_admin_features', 'clintra_forms', 'clintra_jobs', 'clintra_links'];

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

test('the four function roles are NOLOGIN BYPASSRLS roles whose only member is the migration owner', function () {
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

test('the worker can execute the review job functions only and holds no table or column privilege', function () {
    $reachable = $this->asOwner()->select(<<<'SQL'
        SELECT n.nspname||'.'||p.proname AS name FROM pg_proc p JOIN pg_namespace n ON n.oid=p.pronamespace
        WHERE n.nspname NOT IN ('pg_catalog','information_schema')
          AND has_schema_privilege('clintra_worker',n.oid,'USAGE')
          AND has_function_privilege('clintra_worker',p.oid,'EXECUTE') ORDER BY 1
    SQL);
    expect(array_column($reachable, 'name'))->toBe(['public.messages_claim', 'public.messages_enqueue', 'public.messages_finish',
        'public.messages_link', 'public.review_claim', 'public.review_finish', 'public.turn_candidates', 'public.turn_enqueue']);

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

/**
 * What each function role holds, as migrations gave it, exactly what its
 * functions read and write: clintra_forms owns publish_form and archive_form
 * (2026_09_12_000095_add_form_publishing.php); clintra_jobs owns the review
 * worker's review_claim and review_finish, and clintra_admin_features the
 * panel's admin_set_review_settings (2026_09_12_000098_add_visit_reviews.php).
 *
 * @return array{functions: list<string>, executes: list<string>, privileges: list<string>}
 */
function featureRoleExpectations(string $role): array
{
    $columns = fn (string $table, string $privilege, array $names, string $schema = 'public') => array_map(fn ($name) => "{$schema}.{$table}.{$name}:{$privilege}", $names);
    $sorted = function (array $privileges): array {
        // Table grants first, then the column grants in the catalogue's order.
        $tables = array_values(array_filter($privileges, fn ($grant) => substr_count($grant, '.') === 1));
        $cols = array_values(array_filter($privileges, fn ($grant) => substr_count($grant, '.') === 2));
        sort($tables);
        sort($cols);

        return [...$tables, ...$cols];
    };
    if ($role === 'clintra_jobs') {
        return ['functions' => ['public.auto_message_ledger', 'public.booking_link_blocker', 'public.messages_claim', 'public.messages_enqueue',
            'public.messages_finish', 'public.messages_link', 'public.messages_webhook', 'public.review_claim', 'public.review_finish',
            'public.turn_candidates', 'public.turn_day_facts', 'public.turn_enqueue', 'public.turn_session_running'],
            // The clinic day (000106): its functions call clinic_day() and clinic_time().
            'executes' => ['public.clinic_day', 'public.clinic_time'], 'privileges' => $sorted([
            // Whether a visit's session still runs after 01:00 (000106): the hours' ends.
            'public.schedule_exceptions.end_time:SELECT',
            'public.schedules.end_time:SELECT',
            // A manual confirmation counts only for the current booking and when it was marked sent (000107).
            ...$columns('messages', 'SELECT', ['marked_sent_at', 'patient_id']),
            'public.device_syncs.location_id:SELECT',
            // The live turn's automatic messages (000105): the day's facts, the front desk's messages, the switch, and
            // a skip's reason (one skipped for no movement is queued again).
            'public.auto_messages.reason:SELECT',
            'public.clinic_message_settings.turn:SELECT',
            ...$columns('day_state', 'SELECT', ['date', 'delay_minutes', 'location_id', 'practitioner_id']),
            ...$columns('device_syncs', 'SELECT', ['org_id', 'synced_at']),
            ...$columns('messages', 'SELECT', ['attempted_at', 'template_key', 'visit_id']),
            ...$columns('schedule_exceptions', 'SELECT', ['date', 'practitioner_id', 'start_time', 'type']),
            ...$columns('schedules', 'SELECT', ['location_id', 'practitioner_id', 'start_time', 'weekday']),
            ...$columns('turn_settings', 'SELECT', ['enabled', 'location_id', 'near_at']),
            ...$columns('visits', 'SELECT', ['arrived_at', 'ended_at', 'position', 'started_at']),
            // The automatic messages' (000100): the queue, the claim's checks, the link it makes, the webhook's answers.
            ...$columns('auto_messages', 'INSERT', ['booked_at', 'created_at', 'id', 'location_id', 'org_id', 'patient_id', 'status', 'template_key', 'updated_at', 'visit_at', 'visit_id']),
            ...$columns('auto_messages', 'SELECT', ['booked_at', 'claimed_at', 'created_at', 'id', 'org_id', 'patient_id', 'provider_message_id', 'rev', 'sent_at', 'status', 'template_key', 'visit_at', 'visit_id']),
            ...$columns('auto_messages', 'UPDATE', ['claimed_at', 'provider_message_id', 'reason', 'sent_at', 'status', 'updated_at']),
            ...$columns('clinic_message_settings', 'SELECT', ['confirmation', 'enabled', 'monthly_cap', 'org_id', 'reminder']),
            ...$columns('patients', 'SELECT', ['messages_opt_out', 'org_id', 'rev']),
            'public.patients.messages_opt_out:UPDATE',
            ...$columns('practitioners', 'SELECT', ['full_name', 'id']),
            ...$columns('visit_links', 'INSERT', ['created_at', 'created_by', 'expires_at', 'id', 'org_id', 'token_hash', 'visit_id']),
            'public.visit_links.rev:SELECT',
            ...$columns('visit_responses', 'INSERT', ['source_message_id']),
            'public.visit_responses.source_message_id:SELECT',
            ...$columns('visits', 'SELECT', ['created_by', 'patient_id', 'practitioner_id']),
            // Granted first for the link page (000099), still used by the message functions after it moved (000102).
            ...$columns('locations', 'SELECT', ['id', 'phone']),
            ...$columns('organizations', 'SELECT', ['id', 'name']),
            ...$columns('sync_ledger', 'INSERT', ['actor_membership_id', 'applied_at', 'client_created_at', 'device_id', 'entity', 'entity_id', 'op_id', 'org_id', 'rev']),
            ...$columns('visit_links', 'SELECT', ['created_by', 'id', 'org_id']),
            ...$columns('visit_responses', 'INSERT', ['created_at', 'id', 'link_id', 'org_id', 'response', 'visit_id']),
            ...$columns('visits', 'SELECT', ['created_at', 'id', 'location_id', 'org_id', 'scheduled_at', 'status', 'visit_date']),
            ...$columns('patients', 'SELECT', ['full_name', 'id', 'phone']),
            ...$columns('visit_reviews', 'SELECT', ['created_at', 'id', 'input', 'input_tokens', 'output_tokens', 'patient_id', 'prompt_version', 'provider', 'status']),
            ...$columns('visit_reviews', 'UPDATE', ['failure', 'finished_at', 'input', 'input_tokens', 'model', 'output_tokens', 'result', 'started_at', 'status']),
        ])];
    }
    if ($role === 'clintra_links') {
        // The link page's own (000102): what it shows and the answer it writes.
        return ['functions' => ['public.link_page', 'public.link_respond'], 'executes' => ['public.clinic_day', 'public.clinic_time'], 'privileges' => $sorted([
            ...$columns('locations', 'SELECT', ['id', 'name', 'phone']),
            ...$columns('organizations', 'SELECT', ['id', 'name']),
            ...$columns('sync_ledger', 'INSERT', ['actor_membership_id', 'applied_at', 'client_created_at', 'device_id', 'entity', 'entity_id', 'op_id', 'org_id', 'rev']),
            ...$columns('visit_links', 'SELECT', ['created_at', 'created_by', 'expires_at', 'id', 'org_id', 'token_hash', 'visit_id']),
            ...$columns('visit_responses', 'INSERT', ['created_at', 'id', 'link_id', 'org_id', 'response', 'visit_id']),
            ...$columns('visit_responses', 'SELECT', ['created_at', 'id', 'response', 'visit_id']),
            ...$columns('visits', 'SELECT', ['created_at', 'id', 'location_id', 'scheduled_at', 'status', 'visit_date']),
            // The live turn (000103): the day's anonymous rows, its delay and start, the branch's setting and last sync.
            ...$columns('day_state', 'SELECT', ['date', 'delay_minutes', 'location_id', 'practitioner_id']),
            ...$columns('device_syncs', 'SELECT', ['org_id', 'synced_at']),
            ...$columns('schedule_exceptions', 'SELECT', ['date', 'practitioner_id', 'start_time', 'type']),
            ...$columns('schedules', 'SELECT', ['location_id', 'practitioner_id', 'start_time', 'weekday']),
            ...$columns('turn_settings', 'SELECT', ['enabled', 'location_id', 'near_at']),
            ...$columns('visits', 'SELECT', ['arrived_at', 'ended_at', 'position', 'practitioner_id', 'started_at']),
        ])];
    }
    if ($role === 'clintra_admin_features') {
        return ['functions' => ['platform.admin_set_message_settings', 'platform.admin_set_review_settings'],
            'executes' => ['platform.admin_log_write', 'platform.admin_session_actor'], 'privileges' => $sorted([
                ...$columns('admin_sessions', 'SELECT', ['id', 'ip', 'user_agent'], 'platform'),
                ...$columns('clinic_message_settings', 'INSERT', ['confirmation', 'enabled', 'monthly_cap', 'org_id', 'reminder', 'turn', 'updated_at']),
                ...$columns('clinic_message_settings', 'SELECT', ['org_id', 'turn']),
                ...$columns('clinic_message_settings', 'UPDATE', ['confirmation', 'enabled', 'monthly_cap', 'reminder', 'turn', 'updated_at']),
                ...$columns('clinic_review_settings', 'INSERT', ['mode', 'monthly_cap', 'org_id', 'updated_at']),
                ...$columns('clinic_review_settings', 'SELECT', ['mode', 'org_id']),
                ...$columns('clinic_review_settings', 'UPDATE', ['mode', 'monthly_cap', 'updated_at']),
                'public.organizations.id:SELECT',
            ])];
    }
    $templateInsert = ['default_count', 'gap_days', 'generation', 'id', 'key', 'name', 'org_id', 'pricing_mode', 'provider_label', 'resource_type', 'stall_days', 'unit_label'];
    $templateColumns = [...$templateInsert, 'archived_at', 'rev'];
    $privileges = [
        'public.form_definitions:SELECT',
        'public.specialty_templates:SELECT',
        ...$columns('audit_log', 'INSERT', ['action', 'actor_membership_id', 'after', 'at', 'before', 'entity', 'entity_id', 'id', 'org_id']),
        ...$columns('form_definitions', 'INSERT', ['id', 'is_current', 'schema', 'template_id', 'version']),
        ...$columns('form_definitions', 'SELECT', ['id', 'is_current', 'rev', 'schema', 'template_id', 'version']),
        'public.form_definitions.is_current:UPDATE',
        ...$columns('memberships', 'SELECT', ['id', 'is_active', 'org_id', 'role']),
        ...$columns('practitioners', 'SELECT', ['id', 'org_id', 'specialty_id']),
        ...$columns('specialty_templates', 'INSERT', $templateInsert),
        ...$columns('specialty_templates', 'SELECT', $templateColumns),
        'public.specialty_templates.archived_at:UPDATE',
        'public.specialty_templates.name:UPDATE',
        ...$columns('sync_ledger', 'INSERT', ['actor_membership_id', 'applied_at', 'client_created_at', 'device_id', 'entity', 'entity_id', 'op_id', 'org_id', 'rev']),
    ];

    return [
        'functions' => ['public.archive_form', 'public.publish_form'],
        'executes' => ['public.current_membership', 'public.current_org'],
        'privileges' => $sorted($privileges),
    ];
}

test('the function roles own, execute and hold only what a migration gave them', function () {
    foreach (FEATURE_FUNCTION_ROLES as $role) {
        $expected = featureRoleExpectations($role);
        expect(featureRoleFunctions($role))->toBe($expected['functions'], $role);
        expect(featureRolePrivileges($role))->toBe($expected['privileges'], $role);
        $executable = $this->asOwner()->select(<<<'SQL'
            SELECT n.nspname||'.'||p.proname AS name FROM pg_proc p JOIN pg_namespace n ON n.oid=p.pronamespace
            WHERE n.nspname NOT IN ('pg_catalog','information_schema') AND p.proowner <> ?::regrole
              AND has_schema_privilege(?, n.oid, 'USAGE') AND has_function_privilege(?, p.oid, 'EXECUTE') ORDER BY 1
        SQL, [$role, $role, $role]);
        expect(array_column($executable, 'name'))->toBe($expected['executes'], $role);
    }
});

test('job, link page and settings functions execute only under the roles that need them', function () {
    foreach (['review_claim()' => 'clintra_worker', 'review_finish(uuid, jsonb)' => 'clintra_worker',
        'link_page(text)' => 'clintra_app', 'link_respond(text, text)' => 'clintra_app',
        'messages_enqueue(timestamptz)' => 'clintra_worker', 'messages_claim(timestamptz, text)' => 'clintra_worker',
        'messages_finish(uuid, jsonb)' => 'clintra_worker', 'messages_webhook(jsonb)' => 'clintra_app',
        'platform.admin_set_message_settings(uuid, text, uuid, boolean, boolean, boolean, integer, uuid, boolean)' => 'clintra_admin_app',
        'turn_candidates(timestamptz)' => 'clintra_worker', 'turn_enqueue(timestamptz, uuid, text)' => 'clintra_worker',
        'messages_link(uuid, text)' => 'clintra_worker',
        'booking_link_blocker(uuid, uuid, timestamptz, timestamptz, timestamptz, text, boolean)' => null,
        'platform.admin_set_review_settings(uuid, text, uuid, text, integer, boolean, uuid)' => 'clintra_admin_app'] as $signature => $grantee) {
        $grantees = array_column($this->asOwner()->select(<<<'SQL'
            SELECT DISTINCT r.rolname FROM pg_roles r WHERE has_function_privilege(r.oid, ?::regprocedure, 'EXECUTE')
              AND r.rolname NOT IN ('clintra_jobs', 'clintra_links', 'clintra_admin_features', 'clintra_owner') AND NOT r.rolsuper ORDER BY 1
        SQL, [$signature]), 'rolname');
        expect($grantees)->toBe($grantee === null ? [] : [$grantee], $signature);
    }
});

test('the form functions are executed by the app connection only', function () {
    foreach (['publish_form', 'archive_form'] as $function) {
        $grantees = array_column($this->asOwner()->select(<<<'SQL'
            SELECT DISTINCT r.rolname FROM pg_roles r WHERE has_function_privilege(r.oid, (?||'(jsonb)')::regprocedure, 'EXECUTE')
              AND r.rolname NOT IN ('clintra_forms', 'clintra_owner') AND NOT r.rolsuper ORDER BY 1
        SQL, [$function]), 'rolname');
        expect($grantees)->toBe(['clintra_app'], $function);
    }
});

test('none of the five roles may create objects in a schema or the database', function () {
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

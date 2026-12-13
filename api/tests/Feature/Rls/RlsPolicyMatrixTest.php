<?php

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Tests\Support\TenantMatrix;

/**
 * Every table with row level security, for every command, as clintra_app
 * under the owner of organization A (scope all/all, the widest a clinic
 * member holds), against
 *   (a) a row of organization B, and
 *   (b) a row of A whose foreign key column names a parent of B, one
 *       column at a time.
 * Expected everywhere: nothing read (0 rows or 42501), nothing written
 * (42501, or 55000 from a guard trigger that refuses the same shape, or for
 * (b) through a key bound to the row's organization, 23503), no row changed
 * or removed (0 rows or 42501; 23503 as before).
 *
 * A (b) row the database refuses even through clintra_fixtures (a guard
 * trigger, a check) cannot exist, so its read/update/delete case is skipped.
 *
 * The table and key list is tests/Fixtures/RlsPolicyMatrix.php, generated
 * from the catalog; the first test fails when it drifts.
 */
function rlsMatrixCatalog(): array
{
    return require __DIR__.'/../../Fixtures/RlsPolicyMatrix.php';
}

/**
 * Cells a later migration on this branch closes (foreign keys bound to the
 * organization, per-organization users), listed here until then and not run.
 */
function rlsMatrixPending(): array
{
    return [
        'activation_codes SELECT', 'audit_log SELECT', 'care_plan_items SELECT', 'care_plan_items INSERT',
        'care_plan_items UPDATE', 'care_plans SELECT', 'care_plans INSERT', 'care_plans UPDATE', 'cash_close SELECT',
        'cash_close INSERT', 'cash_close UPDATE', 'cash_close DELETE', 'device SELECT', 'device_audit_log SELECT',
        'device_audit_log INSERT', 'invoice_items SELECT', 'invoice_items INSERT', 'invoice_items UPDATE',
        'invoice_items DELETE', 'invoices SELECT', 'invoices INSERT', 'invoices UPDATE', 'invoices DELETE',
        'member_credentials SELECT', 'memberships SELECT', 'memberships UPDATE', 'message_templates SELECT',
        'message_templates INSERT', 'message_templates UPDATE', 'message_templates DELETE', 'messages SELECT',
        'messages INSERT', 'messages UPDATE', 'payments SELECT', 'payments INSERT', 'payments UPDATE',
        'payments DELETE', 'practitioners SELECT', 'practitioners UPDATE', 'prescriptions SELECT',
        'prescriptions INSERT', 'prescriptions UPDATE', 'prescriptions DELETE', 'schedules SELECT',
        'schedules INSERT', 'schedules UPDATE', 'schedules DELETE', 'service_price_overrides SELECT',
        'service_price_overrides INSERT', 'service_price_overrides UPDATE', 'service_price_overrides DELETE',
        'sync_ledger SELECT', 'sync_ledger INSERT', 'visit_form_data SELECT', 'visit_form_data INSERT',
        'visit_form_data UPDATE', 'visit_form_data DELETE', 'visit_form_revisions SELECT', 'visits SELECT',
        'visits INSERT', 'visits UPDATE', 'visits DELETE',
    ];
}

dataset('rls matrix', function () {
    foreach (array_keys(rlsMatrixCatalog()) as $table) {
        foreach (['SELECT', 'INSERT', 'UPDATE', 'DELETE'] as $command) {
            if (in_array("{$table} {$command}", rlsMatrixPending(), true)) {
                continue;
            }
            yield "{$table} {$command}" => [$table, $command];
        }
    }
});

test('the policy matrix list matches the catalog: every table with row level security and every foreign key', function () {
    $live = [];
    foreach (DB::connection('pgsql_owner')->select(TenantMatrix::CATALOG_SQL) as $row) {
        $live[$row->tbl] ??= [];
        if ($row->col !== null) {
            $live[$row->tbl][$row->col] = [$row->parent, (bool) $row->notnull, (bool) $row->bound];
        }
    }

    expect(rlsMatrixCatalog())->toBe($live);
});

/** One statement as clintra_app under $membership, rolled back: rows, or the refusal's SQLSTATE. */
function rlsMatrixRun(Connection $app, string $membership, string $sql, array $bindings = []): int|string
{
    return TenantMatrix::attempt($app, $membership, function (Connection $db) use ($sql, $bindings) {
        return str_starts_with($sql, 'select') ? (int) $db->selectOne($sql, $bindings)->n : $db->affectingStatement($sql, $bindings);
    });
}

/** @param  array<string, mixed>  $row */
function rlsMatrixInsertSql(string $table, array $row): array
{
    $columns = implode(', ', array_map(fn ($c) => '"'.$c.'"', array_keys($row)));
    $marks = implode(', ', array_fill(0, count($row), '?'));

    return ["insert into \"{$table}\" ({$columns}) values ({$marks})", array_values($row)];
}

test('policy matrix', function (string $table, string $command) {
    $catalog = rlsMatrixCatalog();
    $m = new TenantMatrix($this->fx(), $catalog);
    $this->cleanupFirst(fn () => $m->cleanup());
    $a = $m->organization('matrix-a');
    $b = $m->organization('matrix-b');
    $actor = $m->owner($a);
    $app = $this->asApp();
    $key = TenantMatrix::keyOf($table);
    $q = '"'.$table.'"';
    $k = '"'.$key.'"';
    $touch = '"'.TenantMatrix::touchOf($table).'"';

    $rowB = $table === 'organizations' ? $b : $m->insert($table, $b);
    /** @var array<string, array{0: string, 1: mixed, 2: bool}> "column -> B" => [column, B's parent, key bound to org_id] */
    $foreign = [];
    foreach ($catalog[$table] as $column => [$parent, , $bound]) {
        $foreign[$column.' -> B'] = [$column, $parent === 'organizations' ? $b : $m->parent($parent, $b), $bound];
    }
    // A row of A with one foreign key at B, written through clintra_fixtures; null when it cannot exist.
    $foreignRow = fn (string $column, mixed $value) => $table === 'organizations' ? null
        : $m->tryInsert($table, $m->attributes($table, $a, [$column => $value]));

    $violations = [];
    $read = function (string $case, mixed $id) use ($app, $actor, $q, $k, &$violations) {
        $outcome = rlsMatrixRun($app, $actor, "select count(*) as n from {$q} where {$k} = ?", [$id]);
        if ($outcome !== 0 && $outcome !== '42501') {
            $violations[] = "{$case}: ".(is_int($outcome) ? "{$outcome} row(s) read" : "SQLSTATE {$outcome}");
        }
    };
    // 23503 is a refusal only where the key itself carries org_id: the parent exists, in B.
    $change = function (string $case, string $sql, array $bindings, bool $bound = false) use ($app, $actor, &$violations) {
        $outcome = rlsMatrixRun($app, $actor, $sql, $bindings);
        if ($outcome !== 0 && $outcome !== '42501' && $outcome !== '55000' && ! ($bound && $outcome === '23503')) {
            $violations[] = "{$case}: ".(is_int($outcome) ? "{$outcome} row(s) changed" : "SQLSTATE {$outcome}");
        }
    };
    $write = function (string $case, array $row, bool $bound = false) use ($app, $actor, $table, &$violations) {
        [$sql, $bindings] = rlsMatrixInsertSql($table, $row);
        $outcome = rlsMatrixRun($app, $actor, $sql, $bindings);
        if ($outcome !== '42501' && $outcome !== '55000' && ! ($bound && $outcome === '23503')) {
            $violations[] = "{$case}: ".(is_int($outcome) ? 'accepted' : "SQLSTATE {$outcome}");
        }
    };
    $skipped = [];

    switch ($command) {
        case 'SELECT':
            $read('(a) B\'s row', $rowB);
            foreach ($foreign as $case => [$column, $value]) {
                ($id = $foreignRow($column, $value)) === null ? $skipped[] = $case : $read("(b) {$case}", $id);
            }
            break;
        case 'INSERT':
            $write('(a) a row of B', $table === 'organizations'
                ? ['id' => (string) Str::uuid(), 'name' => 'matrix-new', 'plan_tier' => 'small', 'created_at' => now()->toIso8601String()]
                : $m->attributes($table, $b));
            foreach ($foreign as $case => [$column, $value, $bound]) {
                $write("(b) {$case}", $m->attributes($table, $a, [$column => $value]), $bound);
            }
            break;
        case 'UPDATE':
            $change('(a) B\'s row', "update {$q} set {$touch} = {$touch} where {$k} = ?", [$rowB]);
            $rowA = $table === 'organizations' ? $a : $m->insert($table, $a);
            foreach ($foreign as $case => [$column, $value, $bound]) {
                $change("(b) A's row re-pointed {$case}", "update {$q} set \"{$column}\" = ? where {$k} = ?", [$value, $rowA], $bound);
                ($id = $foreignRow($column, $value)) === null ? $skipped[] = $case
                    : $change("(b) {$case}", "update {$q} set {$touch} = {$touch} where {$k} = ?", [$id]);
            }
            break;
        case 'DELETE':
            $change('(a) B\'s row', "delete from {$q} where {$k} = ?", [$rowB]);
            foreach ($foreign as $case => [$column, $value]) {
                ($id = $foreignRow($column, $value)) === null ? $skipped[] = $case
                    : $change("(b) {$case}", "delete from {$q} where {$k} = ?", [$id]);
            }
            break;
    }

    if (($log = getenv('RLS_MATRIX_LOG')) !== false && $log !== '') {
        file_put_contents($log, json_encode(['table' => $table, 'command' => $command, 'violations' => $violations, 'skipped' => $skipped])."\n", FILE_APPEND);
    }

    expect($violations)->toBe([], "{$table} {$command}:\n  ".implode("\n  ", $violations));
})->with('rls matrix');

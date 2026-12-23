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

dataset('rls matrix', function () {
    foreach (array_keys(rlsMatrixCatalog()) as $table) {
        foreach (['SELECT', 'INSERT', 'UPDATE', 'DELETE'] as $command) {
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
    // An update touches a column clintra_app may update, so the probe reaches the row policy (0 rows)
    // instead of stopping at the column privilege (42501) as it would on a fixed column (000083, 000088).
    // A table with no such column refuses every update by privilege, which the probe accepts.
    $writable = DB::connection('pgsql_owner')->selectOne(
        "SELECT a.attname FROM pg_attribute a WHERE a.attrelid = ?::regclass AND a.attnum > 0 AND NOT a.attisdropped
           AND has_column_privilege('clintra_app', a.attrelid, a.attnum, 'UPDATE') ORDER BY a.attnum LIMIT 1", [$table])?->attname;
    $touch = '"'.($writable ?? TenantMatrix::touchOf($table)).'"';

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
    // $policy: the statement may only be refused by the row policy (0 rows) or a guard trigger, never by a privilege.
    $change = function (string $case, string $sql, array $bindings, bool $bound = false, bool $policy = false) use ($app, $actor, &$violations) {
        $outcome = rlsMatrixRun($app, $actor, $sql, $bindings);
        if ($policy && $outcome === '42501') {
            $violations[] = "{$case}: refused by privilege (42501), so the row policy was never tested";
        } elseif ($outcome !== 0 && $outcome !== '42501' && $outcome !== '55000' && ! ($bound && $outcome === '23503')) {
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
            $change('(a) B\'s row', "update {$q} set {$touch} = {$touch} where {$k} = ?", [$rowB], policy: $writable !== null);
            $rowA = $table === 'organizations' ? $a : $m->insert($table, $a);
            foreach ($foreign as $case => [$column, $value, $bound]) {
                $change("(b) A's row re-pointed {$case}", "update {$q} set \"{$column}\" = ? where {$k} = ?", [$value, $rowA], $bound);
                ($id = $foreignRow($column, $value)) === null ? $skipped[] = $case
                    : $change("(b) {$case}", "update {$q} set {$touch} = {$touch} where {$k} = ?", [$id], policy: $writable !== null);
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

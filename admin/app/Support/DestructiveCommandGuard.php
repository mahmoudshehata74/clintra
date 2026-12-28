<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * migrate:fresh, refresh, reset, rollback and db:wipe run only on clintra_test.
 *
 * A worktree's `.env` names the dev database, and hand-run `migrate:fresh`
 * commands wiped it more than once. Laravel's own prohibition is turned on
 * whenever any Postgres connection names another database, so the dev
 * database and every server refuse these commands before connecting.
 */
final class DestructiveCommandGuard
{
    /**
     * @param  array<string, array<string, mixed>>  $connections  config('database.connections')
     */
    public static function apply(array $connections): void
    {
        $onlyTest = true;
        foreach ($connections as $connection) {
            // A DB_URL names its own database over `database`: one set at all is not taken as the test database.
            if (($connection['driver'] ?? null) === 'pgsql' && (($connection['database'] ?? null) !== TestingDatabaseGuard::DATABASE
                || trim((string) ($connection['url'] ?? '')) !== '')) {
                $onlyTest = false;
            }
        }
        DB::prohibitDestructiveCommands(! $onlyTest);
    }
}

<?php

namespace App\Support;

use RuntimeException;

/**
 * The testing environment runs on clintra_test and nowhere else.
 *
 * `php artisan … --env=testing` reads `.env.testing` when it exists and
 * falls back to `.env` (the dev database) when it does not, while the
 * environment is still "testing". A worktree without `.env.testing` once ran
 * a migration on the dev database that way. This guard refuses such a run
 * before any command, test or server touches a database: every Postgres
 * connection must name clintra_test, whatever loaded the configuration.
 */
final class TestingDatabaseGuard
{
    public const DATABASE = 'clintra_test';

    /**
     * @param  array<string, array<string, mixed>>  $connections  config('database.connections')
     */
    public static function check(string $environment, array $connections): void
    {
        if ($environment !== 'testing') {
            return;
        }
        foreach ($connections as $name => $connection) {
            if (($connection['driver'] ?? null) !== 'pgsql') {
                continue;
            }
            $database = $connection['database'] ?? null;
            if ($database !== self::DATABASE) {
                throw new RuntimeException(sprintf(
                    'The testing environment runs only on the %s database, but connection "%s" names "%s". '
                    .'Copy api/.env.testing into this checkout (api/README.md, "Test database") or set DB_DATABASE=%s.',
                    self::DATABASE, $name, is_string($database) ? $database : '', self::DATABASE,
                ));
            }
        }
    }
}

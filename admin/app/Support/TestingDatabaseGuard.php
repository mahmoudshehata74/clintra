<?php

namespace App\Support;

use RuntimeException;

/**
 * The panel's testing environment runs on clintra_test and nowhere else.
 *
 * `--env=testing` falls back to `.env` when `.env.testing` is missing, and the
 * panel's own default database is the dev one, so this refuses the run before
 * a command, test or server opens a connection (same rule as the API's guard).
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
            $database = $connection['database'] ?? null;
            if ($database !== self::DATABASE) {
                throw new RuntimeException(sprintf(
                    'The testing environment runs only on the %s database, but connection "%s" names "%s". '
                    .'Copy admin/.env.testing into this checkout (admin/README.md, "Tests") or set DB_DATABASE=%s.',
                    self::DATABASE, $name, is_string($database) ? $database : '', self::DATABASE,
                ));
            }
        }
    }
}

<?php

namespace App\Support;

use Closure;
use Illuminate\Console\Command;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use RuntimeException;

/**
 * PANEL_TOTP_KEY for the break-glass admin commands. The API never keeps the
 * key: an operator types it at a hidden prompt (or a deploy script pipes it
 * on stdin), never in argv, the environment or a log. It reaches Postgres as a
 * bound, transaction-local setting.
 */
class PanelTotpKey
{
    public const PATTERN = '/^[A-Za-z0-9+\/]{43}=$/D';

    /** Returns null when the answer is not a key; the value is never echoed. */
    public function ask(Command $command, string $label): ?string
    {
        $value = $command->getInput()->isInteractive() ? $command->secret($label) : fgets(STDIN);
        $value = is_string($value) ? trim($value) : '';

        return preg_match(self::PATTERN, $value) ? $value : null;
    }

    public static function generate(): string
    {
        return base64_encode(random_bytes(32));
    }

    public static function bind(Connection $db, string $key, string $setting = 'clintra.totp_key'): void
    {
        $db->selectOne('SELECT set_config(?, ?, true)', [$setting, $key]);
    }

    /** A database error raised here may carry the key in its bindings: rethrow without them. */
    public static function guard(Closure $work): mixed
    {
        try {
            return $work();
        } catch (QueryException $exception) {
            throw new RuntimeException('The database refused the operation (SQLSTATE '.$exception->getCode().').');
        }
    }
}

<?php

use App\Support\DestructiveCommandGuard;
use Illuminate\Database\Console\Migrations\FreshCommand;
use Illuminate\Database\Console\Migrations\RollbackCommand;
use Illuminate\Database\Console\WipeCommand;
use Symfony\Component\Process\Process;

$pgsql = fn (string $database) => ['driver' => 'pgsql', 'database' => $database];

/** Whether Laravel's Prohibitable trait currently refuses the given command. */
function commandIsProhibited(string $command): bool
{
    return (new ReflectionProperty($command, 'prohibitedFromRunning'))->getValue();
}

afterEach(fn () => DestructiveCommandGuard::apply(config('database.connections')));

test('destructive commands run only when every Postgres connection names clintra_test', function () use ($pgsql) {
    DestructiveCommandGuard::apply(['pgsql' => $pgsql('clintra_test'), 'pgsql_owner' => $pgsql('clintra_test'), 'sqlite' => ['driver' => 'sqlite', 'database' => 'x']]);
    expect(commandIsProhibited(FreshCommand::class))->toBeFalse();

    DestructiveCommandGuard::apply(['pgsql' => $pgsql('clintra_test'), 'pgsql_owner' => $pgsql('clintra')]);
    expect(commandIsProhibited(FreshCommand::class))->toBeTrue()
        ->and(commandIsProhibited(RollbackCommand::class))->toBeTrue()
        ->and(commandIsProhibited(WipeCommand::class))->toBeTrue();

    DestructiveCommandGuard::apply(['pgsql' => ['driver' => 'pgsql']]);
    expect(commandIsProhibited(FreshCommand::class))->toBeTrue();

    // A URL names its own database, whatever `database` says.
    DestructiveCommandGuard::apply(['pgsql' => $pgsql('clintra_test') + ['url' => 'pgsql://u:p@127.0.0.1/clintra']]);
    expect(commandIsProhibited(FreshCommand::class))->toBeTrue();
});

test('this suite, on clintra_test, may still run fresh', function () {
    expect(commandIsProhibited(FreshCommand::class))->toBeFalse();
});

test('a hand-run migrate:fresh on another database is refused before connecting', function () {
    // A name no server has: without the guard, fresh would fail with a
    // connection error instead of being refused.
    $process = new Process([PHP_BINARY, 'artisan', 'migrate:fresh', '--database=pgsql_owner', '--force', '--no-ansi'], base_path(), ['DB_DATABASE' => 'clintra_guard_probe', 'APP_ENV' => 'local']);
    $process->run();

    expect($process->getExitCode())->not->toBe(0);
    expect($process->getOutput().$process->getErrorOutput())
        ->toContain('prohibited')
        ->not->toContain('SQLSTATE');
});

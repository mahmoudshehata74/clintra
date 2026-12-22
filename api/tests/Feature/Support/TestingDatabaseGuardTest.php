<?php

use App\Support\TestingDatabaseGuard;
use Symfony\Component\Process\Process;

$pgsql = fn (string $database) => ['driver' => 'pgsql', 'database' => $database];

test('the testing environment accepts clintra_test on every Postgres connection and ignores other drivers', function () use ($pgsql) {
    TestingDatabaseGuard::check('testing', [
        'pgsql' => $pgsql('clintra_test'),
        'pgsql_owner' => $pgsql('clintra_test'),
        'sqlite' => ['driver' => 'sqlite', 'database' => 'database.sqlite'],
    ]);
})->throwsNoExceptions();

test('the testing environment refuses any Postgres connection on another database, naming it', function () use ($pgsql) {
    expect(fn () => TestingDatabaseGuard::check('testing', ['pgsql' => $pgsql('clintra_test'), 'pgsql_owner' => $pgsql('clintra')]))
        ->toThrow(RuntimeException::class, 'connection "pgsql_owner" names "clintra"');
    expect(fn () => TestingDatabaseGuard::check('testing', ['pgsql' => $pgsql('clintra_test_copy')]))
        ->toThrow(RuntimeException::class, 'runs only on the clintra_test database');
    expect(fn () => TestingDatabaseGuard::check('testing', ['pgsql' => ['driver' => 'pgsql']]))
        ->toThrow(RuntimeException::class, 'names ""');
});

test('other environments are not checked', function () use ($pgsql) {
    TestingDatabaseGuard::check('local', ['pgsql' => $pgsql('clintra')]);
    TestingDatabaseGuard::check('production', ['pgsql' => $pgsql('clintra')]);
})->throwsNoExceptions();

test('this suite itself runs with every Postgres connection on clintra_test', function () {
    $databases = collect(config('database.connections'))->where('driver', 'pgsql')->pluck('database')->unique()->values()->all();

    expect($databases)->toBe(['clintra_test']);
});

/** Runs artisan in its own process, as a developer would, with DB_DATABASE as given. */
function artisanWithDatabase(string $database, array $arguments): Process
{
    $process = new Process([PHP_BINARY, 'artisan', ...$arguments, '--no-ansi'], base_path(), ['DB_DATABASE' => $database, 'APP_ENV' => false]);
    $process->run();

    return $process;
}

test('artisan --env=testing refuses to start on a database other than clintra_test, before connecting', function () {
    // A name no server has: without the guard, migrate:status would fail
    // with a connection error instead of the guard's message.
    $process = artisanWithDatabase('clintra_guard_probe', ['migrate:status', '--env=testing', '--database=pgsql_owner']);

    expect($process->getExitCode())->not->toBe(0);
    expect($process->getOutput().$process->getErrorOutput())
        ->toContain('runs only on the clintra_test database')
        ->toContain('names "clintra_guard_probe"')
        ->not->toContain('SQLSTATE');
});

test('artisan --env=testing on clintra_test starts normally', function () {
    $process = artisanWithDatabase('clintra_test', ['env', '--env=testing']);

    expect($process->getExitCode())->toBe(0);
    expect($process->getOutput())->toContain('testing');
});

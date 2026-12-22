<?php

use App\Support\TestingDatabaseGuard;
use Symfony\Component\Process\Process;

test('the panel\'s testing environment accepts only clintra_test, and other environments are not checked', function () {
    TestingDatabaseGuard::check('testing', ['pgsql' => ['driver' => 'pgsql', 'database' => 'clintra_test']]);
    TestingDatabaseGuard::check('local', ['pgsql' => ['driver' => 'pgsql', 'database' => 'clintra']]);

    expect(fn () => TestingDatabaseGuard::check('testing', ['pgsql' => ['driver' => 'pgsql', 'database' => 'clintra']]))
        ->toThrow(RuntimeException::class, 'connection "pgsql" names "clintra"');
    expect(fn () => TestingDatabaseGuard::check('testing', ['pgsql' => ['driver' => 'pgsql']]))
        ->toThrow(RuntimeException::class, 'runs only on the clintra_test database');
});

test('this suite itself runs on clintra_test', function () {
    expect(collect(config('database.connections'))->pluck('database')->all())->toBe(['clintra_test']);
});

test('artisan --env=testing refuses to start on a database other than clintra_test, before connecting', function () {
    $process = new Process([PHP_BINARY, 'artisan', 'env', '--env=testing', '--no-ansi'], base_path(), ['DB_DATABASE' => 'clintra_guard_probe', 'APP_ENV' => false]);
    $process->run();

    expect($process->getExitCode())->not->toBe(0);
    expect($process->getOutput().$process->getErrorOutput())->toContain('names "clintra_guard_probe"');

    $process = new Process([PHP_BINARY, 'artisan', 'env', '--env=testing', '--no-ansi'], base_path(), ['DB_DATABASE' => 'clintra_test', 'APP_ENV' => false]);
    $process->run();

    expect($process->getExitCode())->toBe(0);
});

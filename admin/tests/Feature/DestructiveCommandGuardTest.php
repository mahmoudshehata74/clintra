<?php

use App\Support\DestructiveCommandGuard;
use Illuminate\Database\Console\Migrations\FreshCommand;
use Illuminate\Database\Console\WipeCommand;
use Symfony\Component\Process\Process;

afterEach(fn () => DestructiveCommandGuard::apply(config('database.connections')));

test('destructive commands run only on clintra_test', function () {
    $prohibited = fn (string $command) => (new ReflectionProperty($command, 'prohibitedFromRunning'))->getValue();

    expect($prohibited(FreshCommand::class))->toBeFalse();

    DestructiveCommandGuard::apply(['pgsql' => ['driver' => 'pgsql', 'database' => 'clintra']]);
    expect($prohibited(FreshCommand::class))->toBeTrue()->and($prohibited(WipeCommand::class))->toBeTrue();

    DestructiveCommandGuard::apply(['pgsql' => ['driver' => 'pgsql', 'database' => 'clintra_test']]);
    expect($prohibited(WipeCommand::class))->toBeFalse();
});

test('a hand-run db:wipe on another database is refused before connecting', function () {
    $process = new Process([PHP_BINARY, 'artisan', 'db:wipe', '--force', '--no-ansi'], base_path(), ['DB_DATABASE' => 'clintra_guard_probe', 'APP_ENV' => 'local']);
    $process->run();

    expect($process->getExitCode())->not->toBe(0);
    expect($process->getOutput().$process->getErrorOutput())->toContain('prohibited')->not->toContain('SQLSTATE');
});

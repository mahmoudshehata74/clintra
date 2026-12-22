<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('clintra:enforce-ready-identity')->everyMinute()->withoutOverlapping();
Schedule::command('clintra:prune-proof-nonces')->everyMinute()->withoutOverlapping();
Schedule::command('clintra:prune-expired-cache')->hourly()->withoutOverlapping();

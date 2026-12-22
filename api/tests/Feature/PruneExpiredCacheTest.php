<?php

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

test('the cache prune deletes expired cache and lock rows and keeps live ones', function () {
    $tag = 'prune-test-'.Str::uuid().'-';
    $now = now()->getTimestamp();
    DB::table('cache')->insert([
        ['key' => $tag.'expired', 'value' => 'x', 'expiration' => $now - 60],
        ['key' => $tag.'live', 'value' => 'x', 'expiration' => $now + 3600],
    ]);
    DB::table('cache_locks')->insert([
        ['key' => $tag.'expired', 'owner' => 'o', 'expiration' => $now - 60],
        ['key' => $tag.'live', 'owner' => 'o', 'expiration' => $now + 3600],
    ]);

    try {
        $this->artisan('clintra:prune-expired-cache')->assertSuccessful();

        expect(DB::table('cache')->where('key', 'like', $tag.'%')->pluck('key')->all())->toBe([$tag.'live']);
        expect(DB::table('cache_locks')->where('key', 'like', $tag.'%')->pluck('key')->all())->toBe([$tag.'live']);
    } finally {
        DB::table('cache')->where('key', 'like', $tag.'%')->delete();
        DB::table('cache_locks')->where('key', 'like', $tag.'%')->delete();
    }
});

test('the cache prune runs hourly without overlapping', function () {
    $event = collect(app(Schedule::class)->events())->first(fn ($event) => str_contains($event->command ?? '', 'clintra:prune-expired-cache'));

    expect($event?->expression)->toBe('0 * * * *')->and($event->withoutOverlapping)->toBeTrue();
});

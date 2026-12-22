<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PruneExpiredCache extends Command
{
    protected $signature = 'clintra:prune-expired-cache';

    protected $description = 'Delete expired rows of the database cache and its locks';

    public function handle(): int
    {
        // The database store drops an expired row only when that key is read
        // again; per-address rate-limiter keys from one-off clients never are.
        $store = config('cache.stores.database');
        $connection = DB::connection($store['connection'] ?? null);
        foreach ([$store['table'] ?? 'cache', $store['lock_table'] ?? 'cache_locks'] as $table) {
            $connection->table($table)->where('expiration', '<=', now()->getTimestamp())->delete();
        }

        return self::SUCCESS;
    }
}

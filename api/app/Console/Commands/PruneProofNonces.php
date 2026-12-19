<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PruneProofNonces extends Command
{
    protected $signature = 'clintra:prune-proof-nonces';

    protected $description = 'Delete spent request-proof nonces whose proof can no longer be accepted';

    public function handle(): int
    {
        // expires_at already lies past the proof's whole window (RequestProof::NONCE_TTL_SECONDS).
        DB::connection('pgsql_owner')->table('proof_nonces')->where('expires_at', '<', now()->toIso8601String())->delete();

        return self::SUCCESS;
    }
}

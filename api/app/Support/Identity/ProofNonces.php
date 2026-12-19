<?php

namespace App\Support\Identity;

use Illuminate\Support\Facades\DB;

/**
 * The spent nonces of request proofs, in proof_nonces. Written on their own
 * connection (pgsql_nonce, the same clintra_app role) outside the request's
 * transaction, so a request that rolls back has still spent its proof.
 * clintra:prune-proof-nonces deletes them after they expire.
 */
final class ProofNonces
{
    /** True when $nonce was not spent in $scope before; it is then spent for $ttlSeconds. */
    public static function spend(string $scope, string $nonce, int $ttlSeconds): bool
    {
        return DB::connection('pgsql_nonce')->selectOne(<<<'SQL'
            INSERT INTO proof_nonces AS spent (scope, nonce, expires_at) VALUES (?, ?, ?)
            ON CONFLICT (scope, nonce) DO UPDATE SET expires_at = EXCLUDED.expires_at WHERE spent.expires_at < ?
            RETURNING 1 AS spent
            SQL, [$scope, $nonce, now()->addSeconds($ttlSeconds)->toIso8601String(), now()->toIso8601String()]) !== null;
    }
}

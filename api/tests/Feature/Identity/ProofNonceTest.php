<?php

use App\Support\Identity\ProofNonces;
use App\Support\Identity\RequestProof;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\IdentityHarness;
use Tests\Support\TestKey;

/**
 * Spent proof nonces live in proof_nonces, not in the cache: a cache flush or
 * a rolled-back request never makes a proof usable again, and the scheduled
 * prune removes only nonces whose proof is already outside its window.
 */
test('a device proof and a person proof stay spent after the cache is flushed', function () {
    $org = IdentityHarness::org(enforced: true);
    $owner = IdentityHarness::credential($org, $org['ownerId']);
    $uri = '/api/auth/rollout';
    $device = fn () => IdentityHarness::deviceProof($org['deviceKey'], 'GET', $uri, '[]');
    $first = $device();
    $person = IdentityHarness::personProof($owner, 'GET', $uri, '[]');
    $send = fn (string $deviceProof) => IdentityHarness::send($org, 'GET', $uri, headers: [
        'X-Clintra-Device-Proof' => $deviceProof, 'X-Clintra-Person-Proof' => $person,
    ]);

    $send($first)->assertOk();
    Cache::flush();
    IdentityHarness::send($org, 'GET', $uri, credential: $owner, headers: ['X-Clintra-Device-Proof' => $first])->assertUnauthorized();
    $send($device())->assertUnauthorized();
});

test('a nonce spent inside a transaction that rolls back stays spent', function () {
    $scope = 'device-nonce:'.Str::uuid();
    $nonce = IdentityHarness::nonce();
    try {
        DB::transaction(function () use ($scope, $nonce) {
            expect(ProofNonces::spend($scope, $nonce, 660))->toBeTrue();
            throw new RuntimeException('the request failed');
        });
    } catch (RuntimeException) {
    }

    expect(ProofNonces::spend($scope, $nonce, 660))->toBeFalse()
        ->and(ProofNonces::spend('device-nonce:'.Str::uuid(), $nonce, 660))->toBeTrue();
});

test('a proof whose signature fails stores nothing', function () {
    $org = IdentityHarness::org(enforced: true);
    $forged = IdentityHarness::deviceProof(TestKey::make(), 'GET', '/api/sync/pull', '[]');

    IdentityHarness::send($org, 'GET', '/api/sync/pull', headers: ['X-Clintra-Device-Proof' => $forged])->assertUnauthorized();
    expect($this->fx()->table('proof_nonces')->where('scope', 'device-nonce:'.$org['deviceId'])->count())->toBe(0);
});

test('pruning never removes a nonce whose proof is still inside its window, and removes it once it has expired', function () {
    $start = 1_797_000_000_900;
    Carbon::setTestNow(Carbon::createFromTimestampMs($start));
    $org = IdentityHarness::org(enforced: true);
    $uri = '/api/sync/pull';
    // Dated at the far edge: acceptable for 10 minutes after its first use.
    $proof = IdentityHarness::deviceProof($org['deviceKey'], 'GET', $uri, '[]', $start + RequestProof::WINDOW_MS);
    $send = fn () => IdentityHarness::send($org, 'GET', $uri, headers: ['X-Clintra-Device-Proof' => $proof]);
    $rows = fn () => $this->fx()->table('proof_nonces')->where('scope', 'device-nonce:'.$org['deviceId'])->count();

    $send()->assertOk();
    foreach ([0, 300_000, 599_900, 600_000] as $later) {
        Carbon::setTestNow(Carbon::createFromTimestampMs($start + $later));
        expect(RequestProof::withinWindow($start + RequestProof::WINDOW_MS))->toBeTrue();
        $this->artisan('clintra:prune-proof-nonces')->assertSuccessful();
        expect($rows())->toBe(1);
        $send()->assertUnauthorized();
    }

    Carbon::setTestNow(Carbon::createFromTimestampMs($start + (RequestProof::NONCE_TTL_SECONDS + 1) * 1000));
    expect(RequestProof::withinWindow($start + RequestProof::WINDOW_MS))->toBeFalse();
    $this->artisan('clintra:prune-proof-nonces')->assertSuccessful();
    expect($rows())->toBe(0);
    $send()->assertUnauthorized();
});

test('the prune runs every minute on the same schedule as the identity rollout', function () {
    $event = collect(app(Schedule::class)->events())->first(fn ($event) => str_contains($event->command ?? '', 'clintra:prune-proof-nonces'));

    expect($event?->expression)->toBe('* * * * *')->and($event->withoutOverlapping)->toBeTrue();
});

test('clintra_app can spend a nonce but not delete one or change which one it is', function () {
    foreach (['DELETE FROM proof_nonces', "UPDATE proof_nonces SET nonce = 'x'", "UPDATE proof_nonces SET scope = 'x'", 'TRUNCATE proof_nonces'] as $sql) {
        expect(fn () => $this->asApp()->statement($sql))->toThrow(Illuminate\Database\QueryException::class, 'permission denied');
    }
});

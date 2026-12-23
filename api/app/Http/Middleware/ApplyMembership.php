<?php

namespace App\Http\Middleware;

use App\Support\DatabaseSession;
use App\Support\Identity\Identity;
use App\Support\Identity\IdentityStrings;
use App\Support\Identity\RequestProof;
use App\Support\OrganizationSuspension;
use App\Support\RateLimitKey;
use App\Support\Sync\SyncSeqLock;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Wraps the request in a transaction and declares the acting membership to
 * Postgres for Row-Level Security (Decision B — SET LOCAL only lives inside
 * a transaction, which is why the whole request runs in one here).
 *
 * The membership comes from the authenticated device's Sanctum token,
 * verified directly against personal_access_tokens (unprotected by RLS) —
 * deliberately NOT via Laravel's auth:sanctum guard. That guard resolves
 * the token's tokenable (a device row) via an ordinary Eloquent query,
 * which is exactly the kind of RLS-protected read that needs a membership
 * to already be known — the same bootstrapping problem
 * provision_organization/register_device solve for writes
 * (api/docs/rls.md), but for a read, on every single authenticated
 * request, if the tokenable were the RLS-protected `device` table.
 * Verifying the token by hand here, against a table that carries no RLS at
 * all, sidesteps that circularity entirely. App\Models\Device exists only
 * to issue tokens at registration (App\Http\Controllers\DeviceRegistrationController);
 * nothing ever fetches a Device model afterward.
 *
 * X-Membership-Id is trusted ONLY when APP_ENV is literally "local" —
 * checked here, in the middleware itself, not via a config value, so it
 * can never be silently re-enabled by an environment-specific config file
 * shipped to a real environment by mistake.
 *
 * This class carries the entire isolation guarantee for every
 * membership-gated route, so every rejection path below returns the exact
 * same generic 401 body — never a distinguishing message (except to a live
 * device with a valid token that has yet to sign in on an enforced
 * organization, which is told exactly that), and never an
 * uncaught exception that could render as a 500 (confirmed empirically:
 * a token whose id segment wasn't numeric used to reach a raw
 * `WHERE id = 'abc'` query against a bigint column and throw a real
 * QueryException, rendering as 500 with the query text in the message).
 */
class ApplyMembership
{
    /**
     * Requests whose token resolves to nothing, per client address (IPv4, or
     * the IPv6 /64) and minute. The route throttles key on the bearer string,
     * so they never slowed a caller that sends a new made-up token each time.
     * A valid token is neither counted nor refused here.
     */
    private const INVALID_TOKENS_PER_MINUTE = 120;

    public function handle(Request $request, Closure $next): Response
    {
        $credential = $this->resolveCredential($request);

        // Only a token that resolves to nothing meets this limit, so whoever
        // shares an address with a clinic can never lock its devices out.
        if ($credential === null) {
            $invalidKey = RateLimitKey::address('invalid-token', $request->ip());

            if (RateLimiter::tooManyAttempts($invalidKey, self::INVALID_TOKENS_PER_MINUTE)) {
                return response()->json([
                    'error' => 'too_many_attempts',
                    'message' => 'محاولات كثيرة جدًا — حاول لاحقًا',
                    // Only an unrecognized token reaches this limit: a support tab wipes on it as on a 401.
                    'token_state' => 'unrecognized',
                ], 429);
            }
            RateLimiter::hit($invalidKey, 60);

            return $this->unauthenticated();
        }

        return DB::transaction(function () use ($request, $next, $credential) {
            if ($credential['support_read_only']) {
                DB::statement('SET TRANSACTION READ ONLY');
                $request->attributes->set('support_read_only', true);
                if ($request->is('api/sync/push', 'api/audit/push', 'api/staff', 'api/staff/*',
                    'api/auth/*', 'api/support/*')) {
                    return response()->json([
                        'error' => 'support_read_only',
                        'message' => 'جهاز الدعم للقراءة بس، مفيش تغيير بيتحفظ منه',
                    ], 403);
                }
            }
            app(DatabaseSession::class)->applyMembership($credential['membership_id']);
            if ($credential['device_id'] !== null && DB::selectOne('select device_org_disabled(?) as disabled', [$credential['device_id']])->disabled) {
                if (! $request->routeIs('identity.recovery')) {
                    return OrganizationSuspension::response();
                }
                // The device row is hidden while the organization is disabled,
                // so device.proof finds no key: a bound key is checked here.
                $publicKey = DB::selectOne('select device_bound_key(?)::text as key', [$credential['device_id']])->key;
                if ($publicKey !== null) {
                    if (! RequestProof::verifyDevice($request, $credential['device_id'], json_decode($publicKey, associative: true))) {
                        return $this->unauthenticated();
                    }
                    $request->attributes->set('device_proof_verified', true);
                }
                // Recovery validates its own credentials and rate limits before
                // disclosing suspension. check_only prevents every write even
                // if an enable commits before that credential check finishes.
                $request->attributes->set('organization_disabled', true);
                $request->attributes->set('device_id', $credential['device_id']);

                return $next($request);
            }

            // current_org() re-resolves live from `memberships`, scoped to
            // `is_active = true` (see 2026_09_11_170029_enable_rls_policies.php)
            // — this is what actually catches a membership deactivated, or
            // deleted, since the token was issued, without this middleware
            // ever reading the RLS-protected `memberships` table directly.
            // It is also what makes "moved to another org" safe by
            // construction: org scope is never cached anywhere from
            // token-issuance time, only ever resolved fresh, right here,
            // on every request.
            $resolved = DB::selectOne('select current_org() as org_id');

            if ($resolved === null || $resolved->org_id === null) {
                return $this->unauthenticated();
            }

            if ($credential['device_id'] !== null) {
                // A write queued behind activation must check the new policy
                // before the controller applies any operations.
                if (! $credential['support_read_only'] && $request->isMethod('POST')
                    && $request->is('api/sync/push', 'api/audit/push', 'api/staff')) {
                    SyncSeqLock::acquire();
                    if (DB::selectOne('select device_org_disabled(?) as disabled', [$credential['device_id']])->disabled) {
                        return OrganizationSuspension::response();
                    }
                }
                $device = DB::selectOne('select device_exists(?) as exists', [$credential['device_id']]);

                if (! $device->exists) {
                    return $this->unauthenticated();
                }

                $kind = DB::table('device')->where('id', $credential['device_id'])->value('kind');
                if (($kind === 'support') !== $credential['support_read_only']) {
                    return $this->unauthenticated();
                }

                // Identity A1 (docs/design-identity-permissions.md, 3.4): once
                // the organization is enforced, every request carries the
                // device key's proof. Until then nothing here changes: the
                // header is not read at all.
                $enforcedAt = Identity::enforcementTimeForCurrentOrg();
                $request->attributes->set('identity_enforced_at', $enforcedAt);

                if ($enforcedAt !== null) {
                    $publicKey = Identity::devicePublicKey($credential['device_id']);

                    // First sign-in proves the new key in the login controller.
                    if ($publicKey !== null) {
                        if (! RequestProof::verifyDevice($request, $credential['device_id'], $publicKey)) {
                            return $this->unauthenticated();
                        }
                        $request->attributes->set('device_proof_verified', true);
                    } elseif (! $request->routeIs('identity.login', 'identity.recovery')) {
                        // The one 401 that says why: the token and its device
                        // are good, and a password sign-in here is the way on.
                        return response()->json([
                            'error' => 'sign_in_required',
                            'message' => IdentityStrings::get('enforcedDevice'),
                            'identity_enforced_at' => $enforcedAt,
                        ], 401);
                    }
                }
            }

            // Exposed for routes that need to attribute a write to the
            // calling device (e.g. sync_ledger.device_id) — membership_id
            // itself is deliberately not duplicated here, since
            // current_membership() is already the single source of truth
            // for it and every existing route reads it that way.
            $request->attributes->set('device_id', $credential['device_id']);

            return $next($request);
        });
    }

    private function unauthenticated(): Response
    {
        return response()->json([
            'error' => 'unauthenticated',
            'message' => 'يجب تسجيل الدخول',
        ], 401);
    }

    /**
     * @return array{membership_id: string, device_id: ?string, support_read_only: bool}|null device_id is
     *                                                                                        null for the local-only X-Membership-Id bridge, which has no real
     *                                                                                        device behind it.
     */
    private function resolveCredential(Request $request): ?array
    {
        if (app()->environment('local')) {
            $header = $request->header('X-Membership-Id');

            if ($header) {
                return ['membership_id' => $header, 'device_id' => null, 'support_read_only' => false];
            }
        }

        return $this->resolveCredentialFromToken($request);
    }

    /**
     * Replicates Sanctum's own "id|token" lookup (PersonalAccessToken::findToken())
     * by hand, against the raw table — see this class's own doc comment for why.
     *
     * @return array{membership_id: string, device_id: ?string, support_read_only: bool}|null
     */
    private function resolveCredentialFromToken(Request $request): ?array
    {
        $token = $request->bearerToken();

        if (! $token || ! str_contains($token, '|')) {
            return null;
        }

        [$id, $plainTextToken] = explode('|', $token, 2);

        // personal_access_tokens.id is a bigint — a non-numeric or
        // out-of-range id segment must be rejected here, before it ever
        // reaches a WHERE clause bound against that column. Without this,
        // a malformed id throws a real QueryException (confirmed: PHP's
        // pgsql driver cannot bind a non-numeric string to a bigint
        // parameter) that bootstrap/app.php's generic Throwable handler
        // renders as 500 — not 401 — and leaks the query text in debug mode.
        if (! ctype_digit($id) || strlen($id) > 18) {
            return null;
        }

        $row = DB::table('personal_access_tokens')->where('id', $id)->first();

        if (! $row || ! hash_equals($row->token, hash('sha256', $plainTextToken))) {
            return null;
        }

        if ($row->expires_at && now()->greaterThan($row->expires_at)) {
            return null;
        }

        $abilities = json_decode($row->abilities ?? '[]', true) ?? [];
        $supportReadOnly = in_array('support:read-only', $abilities, true);
        $membershipId = null;

        foreach ($abilities as $ability) {
            if (str_starts_with($ability, 'membership:')) {
                $membershipId = substr($ability, strlen('membership:'));

                break;
            }
        }

        if ($membershipId === null) {
            return null;
        }

        // toIso8601String(), not a bare Carbon instance: the query grammar
        // would otherwise format it as a naive "Y-m-d H:i:s" string with no
        // offset, which a Postgres session in a different timezone than
        // config('app.timezone') would misinterpret — see
        // tests/Support/RlsFixtures.php's normalizeTimestamps() for the
        // confirmed failure mode this exact pattern caused elsewhere.
        if (! $supportReadOnly) {
            DB::table('personal_access_tokens')->where('id', $id)->update(['last_used_at' => now()->toIso8601String()]);
        }

        return ['membership_id' => $membershipId, 'device_id' => $row->tokenable_id,
            'support_read_only' => $supportReadOnly];
    }
}

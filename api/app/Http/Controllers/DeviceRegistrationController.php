<?php

namespace App\Http\Controllers;

use App\Http\Requests\RegisterDeviceRequest;
use App\Models\Device;
use App\Support\ActivationCode;
use App\Support\EgyptianPhone;
use App\Support\Identity\IdentityStrings;
use App\Support\Identity\RequestProof;
use App\Support\RateLimitKey;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * POST /api/devices/register — the install-team flow's live counterpart to
 * php artisan clintra:provision (see docs/auth-plan.md's registration
 * credential resolution). No auth middleware: this endpoint IS how a
 * device gets its first credential, so nothing can gate it beforehand.
 *
 * Every credential failure (wrong code, expired, already used, wrong
 * phone) returns the exact same generic response — see
 * register_device(jsonb)'s own doc comment for why they are deliberately
 * not distinguished, in the database function or here.
 */
class DeviceRegistrationController extends Controller
{
    private const MAX_ATTEMPTS = 5;

    private const DECAY_SECONDS = 900;

    /**
     * Failed attempts whose phone or code resolves an organization are
     * counted per organization for a day and reported once past this many —
     * never refused on: a lockout keyed by the organization let anyone who
     * knew an owner's phone block that clinic's registration for a day, while
     * the ~79-bit activation code is what actually stops guessing.
     */
    private const ORG_FAILURES_REPORTED_AFTER = 30;

    private const ORG_DECAY_SECONDS = 86400;

    public function register(RegisterDeviceRequest $request): JsonResponse
    {
        try {
            $phone = EgyptianPhone::normalize($request->string('phone')->toString());
        } catch (InvalidArgumentException) {
            throw ValidationException::withMessages([
                'phone' => 'رقم الهاتف غير صالح',
            ]);
        }

        $activationCode = $request->string('activation_code')->toString();
        $codeHash = ActivationCode::hash($activationCode);

        $ipKey = RateLimitKey::address('device-register', $request->ip());
        $codeKey = RateLimitKey::secret('device-register', $activationCode);
        $globalKey = 'device-register:global';

        if (RateLimiter::tooManyAttempts($ipKey, self::MAX_ATTEMPTS) || RateLimiter::tooManyAttempts($codeKey, self::MAX_ATTEMPTS)) {
            return $this->tooManyAttempts();
        }
        // Across every caller, counted only for requests that reach the database.
        if (RateLimiter::tooManyAttempts($globalKey, (int) config('identity.global_attempts_per_minute.registration'))) {
            return $this->tooManyAttempts();
        }
        RateLimiter::hit($globalKey, 60);

        // The device's own key, when the app sends one, is bound in the
        // registration's transaction. The request carries a device proof
        // signed by that key, so the caller holds it.
        $deviceId = $request->string('device_id')->toString();
        $deviceKey = $request->input('device_public_key');
        if ($deviceKey !== null && ! RequestProof::verifyDevice($request, $deviceId, $deviceKey)) {
            RateLimiter::hit($ipKey, self::DECAY_SECONDS);

            return $this->genericFailure();
        }

        $payload = [
            'device_id' => $deviceId,
            'phone' => $phone,
            'code_hash' => $codeHash,
            'audit_device_id' => (string) Str::uuid(),
            'audit_code_used_id' => (string) Str::uuid(),
            ...($deviceKey !== null ? ['device_public_key' => $deviceKey] : []),
        ];

        try {
            // Default connection (clintra_app) — register_device(jsonb) has
            // EXECUTE granted to clintra_app specifically, since this is a
            // live, unauthenticated request; see the function's own
            // migration comment.
            $row = DB::selectOne('select register_device(?::jsonb) as result', [json_encode($payload, JSON_THROW_ON_ERROR)]);
        } catch (QueryException $error) {
            if ($error->getCode() === 'CL403') {
                return \App\Support\OrganizationSuspension::response();
            }
            // Right code and phone, but the clinic needs a device key this
            // app did not send: an old cached app. Nothing was written.
            if ($error->getCode() === 'CL426') {
                return response()->json([
                    'error' => 'app_update_required',
                    'message' => IdentityStrings::get('appUpdateRequired'),
                ], Response::HTTP_UPGRADE_REQUIRED);
            }
            RateLimiter::hit($ipKey, self::DECAY_SECONDS);
            RateLimiter::hit($codeKey, self::DECAY_SECONDS);
            $this->countOrgFailure($phone, $codeHash);

            return $this->genericFailure();
        }

        RateLimiter::clear($ipKey);
        RateLimiter::clear($codeKey);

        $result = json_decode($row->result, associative: true, flags: JSON_THROW_ON_ERROR);

        // A bare, unfetched instance — see App\Models\Device's own doc
        // comment for why this is never queried from the database.
        $device = new Device(['id' => $result['device_id']]);
        $token = $device->createToken('device', ['membership:'.$result['membership_id']])->plainTextToken;

        return response()->json([
            'token' => $token,
            'device_id' => $result['device_id'],
            'org_id' => $result['org_id'],
            'location_id' => $result['location_id'],
            'membership_id' => $result['membership_id'],
            // The device's own number series (docs/schema.md's v16
            // additions) — it mints invoice and receipt numbers only
            // inside it.
            'series' => $result['series'],
            'organization' => $result['organization'],
            'locations' => $result['locations'],
            'practitioners' => $result['practitioners'],
            'memberships' => $result['memberships'],
            'users' => $result['users'],
            ...(isset($result['identity_enforced_at']) ? ['identity_enforced_at' => $result['identity_enforced_at']] : []),
            ...(isset($result['owner_setup']) ? ['owner_setup' => $result['owner_setup']] : []),
        ]);
    }

    /**
     * Counts a failure against the organization the phone or code resolves
     * (resolve_registration_org, server-side, never from anything the caller
     * merely claims) and logs one warning when the day's count passes the
     * threshold — the org id only, never the phone or the code. Best effort:
     * a failure here never changes the response.
     */
    private function countOrgFailure(string $phone, string $codeHash): void
    {
        try {
            $orgId = DB::selectOne('select resolve_registration_org(?::jsonb) as org_id', [
                json_encode(['phone' => $phone, 'code_hash' => $codeHash], JSON_THROW_ON_ERROR),
            ])->org_id ?? null;
        } catch (Throwable) {
            return;
        }
        if ($orgId === null) {
            return;
        }

        $failures = RateLimiter::hit('device-register:org-failures:'.$orgId, self::ORG_DECAY_SECONDS);
        if ($failures === self::ORG_FAILURES_REPORTED_AFTER + 1) {
            Log::warning('registration_org_failures', ['org_id' => $orgId, 'failures_24h' => $failures]);
        }
    }

    private function tooManyAttempts(): JsonResponse
    {
        // Identical shape regardless of which layer tripped — a
        // "this org is locked" message would itself confirm the org
        // exists, the same credential-guessing oracle this endpoint's
        // generic-failure design already refuses to open elsewhere.
        return response()->json([
            'error' => 'too_many_attempts',
            'message' => 'محاولات كثيرة جدًا — حاول لاحقًا',
        ], Response::HTTP_TOO_MANY_REQUESTS);
    }

    private function genericFailure(): JsonResponse
    {
        return response()->json([
            'error' => 'registration_failed',
            'message' => 'فشل التفعيل — تأكد من رقم الهاتف وكود التفعيل',
        ], Response::HTTP_UNAUTHORIZED);
    }
}

<?php

namespace App\Http\Controllers;

use App\Support\Identity\AuthCall;
use App\Support\Identity\AuthCallFailed;
use App\Support\Identity\Es256;
use App\Support\Identity\IdentityStrings;
use App\Support\Identity\Password;
use App\Support\Identity\Username;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * POST /api/auth/owner-setup: on a clinic enforced from provisioning, the
 * owner creates their account ("إنشاء حسابك") from the clinic's first
 * device — username, password, PIN and this device's credential, in one
 * transaction (auth_set_first_owner_account). The device proves its bound
 * key (device.proof); the function accepts only the first live key-bound
 * device and only while the owner has no password.
 */
final class OwnerSetupController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $input = $request->validate([
            'username' => ['required', 'string', 'max:64'],
            'password' => ['required', 'string', 'max:1024'],
            'pin_hash' => ['required', 'string', 'regex:/^[0-9a-f]{64}$/D'],
            'pin_salt' => ['required', 'string', 'regex:/^[0-9a-f]{32}$/D'],
            'credential_id' => ['required', 'uuid'],
            'credential_public_key' => ['required', 'array'],
        ]);

        if (! Es256::isPublicJwk($input['credential_public_key'])) {
            return response()->json(['error' => 'validation_failed', 'message' => IdentityStrings::get('invalid')], 422);
        }

        $username = Username::normalize($input['username']);
        if ($username === null) {
            return Username::invalid();
        }

        $problem = Password::problem($input['password'], $username);
        if ($problem !== null) {
            return response()->json(['error' => 'password_rejected', 'message' => $problem], 422);
        }

        $credentialId = strtolower($input['credential_id']);

        try {
            $result = AuthCall::run('auth_set_first_owner_account', [
                'device_id' => (string) $request->attributes->get('device_id'),
                'username' => $username,
                'password_hash' => Password::hash($input['password']),
                'pin_hash' => $input['pin_hash'],
                'pin_salt' => $input['pin_salt'],
                'credential_id' => $credentialId,
                'credential_public_key' => $input['credential_public_key'],
                'audit_membership_id' => (string) Str::uuid(),
                'audit_password_id' => (string) Str::uuid(),
                'audit_credential_id' => (string) Str::uuid(),
            ]);
        } catch (AuthCallFailed $e) {
            return match ($e->sqlState) {
                'CL403' => response()->json([
                    'error' => 'owner_setup_unavailable',
                    'message' => IdentityStrings::get('ownerSetupUnavailable'),
                ], 403),
                'CL409' => response()->json([
                    'error' => 'owner_account_exists',
                    'message' => IdentityStrings::get('ownerAccountExists'),
                ], 409),
                '23505' => Username::taken(),
                '22023' => response()->json(['error' => 'validation_failed', 'message' => IdentityStrings::get('invalid')], 422),
                default => throw $e,
            };
        }

        return response()->json([...$result, 'credential_id' => $credentialId]);
    }
}

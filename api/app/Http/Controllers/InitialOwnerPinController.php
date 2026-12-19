<?php

namespace App\Http\Controllers;

use App\Support\Identity\AuthCall;
use App\Support\Identity\AuthCallFailed;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

final class InitialOwnerPinController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        if ($request->attributes->get('device_id') === null) {
            return response()->json(['error' => 'unauthenticated', 'message' => 'يجب تسجيل الدخول'], 401);
        }

        $input = $request->validate([
            'pin_hash' => ['required', 'regex:/^[0-9a-f]{64}$/D'],
            'pin_salt' => ['required', 'regex:/^[0-9a-f]{32}$/D'],
        ]);
        $payload = [
            'pin_hash' => $input['pin_hash'],
            'pin_salt' => $input['pin_salt'],
            'audit_id' => (string) Str::uuid(),
            // The token's own device: only the clinic's first one is accepted.
            'device_id' => $request->attributes->get('device_id'),
        ];

        try {
            $membership = AuthCall::run('set_initial_owner_pin', $payload);
        } catch (AuthCallFailed $e) {
            return match ($e->sqlState) {
                'CL403' => response()->json(['error' => 'not_found', 'message' => 'لم يتم العثور على المورد'], 404),
                'CL409' => response()->json(['error' => 'pin_already_set', 'message' => 'الرقم السري اتعمل بالفعل'], 409),
                '22023' => response()->json(['error' => 'validation_failed', 'message' => 'بيانات غير صالحة'], 422),
                default => throw $e,
            };
        }

        return response()->json(['membership' => $membership]);
    }
}

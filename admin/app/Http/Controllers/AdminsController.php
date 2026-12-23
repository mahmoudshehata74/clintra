<?php

namespace App\Http\Controllers;

use App\Support\Enrolment;
use App\Support\Platform;
use App\Support\Refusal;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/**
 * Adding an admin: a step-up action that issues a one-time enrolment link.
 * With two or more enrolled admins it is a request a second admin approves;
 * whoever completes the creation sees the link once and passes it on. Only
 * the link's hash reaches the database.
 */
final class AdminsController
{
    private function refuse(Request $request, array $result)
    {
        if (($result['all_sessions_ended'] ?? false) || $result['reason'] === 'session_invalid') {
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('filament.admin.auth.login')->withErrors(['auth' => Refusal::adminMessage($result)]);
        }

        return redirect()->route('filament.admin.pages.admins')->withErrors(['auth' => Refusal::adminMessage($result)])
            ->withInput($request->only('email', 'name'));
    }

    public function create(Request $request, Platform $platform)
    {
        $session = Auth::guard('platform')->id();
        $list = $platform->adminList($session);
        if (! $list['ok']) {
            return $this->refuse($request, $list);
        }
        $token = $list['active_admin_count'] < 2 ? Enrolment::token() : null;
        $result = $platform->createAdmin($session, $request->input('otp'), $request->input('email'), $request->input('name'),
            $token === null ? null : Enrolment::hash($token));
        if (! $result['ok']) {
            return $this->refuse($request, $result);
        }
        if ($result['pending']) {
            return redirect()->route('filament.admin.pages.admins')->with('notice', 'طلب إضافة المسؤول مستني موافقة مسؤول تاني');
        }

        return response()->view('pages.enrolment-link', ['link' => Enrolment::link($token), 'email' => strtolower(trim((string) $request->input('email')))]);
    }

    public function approve(Request $request, Platform $platform, string $approval)
    {
        abort_unless(Str::isUuid($approval), 404);
        $token = Enrolment::token();
        $result = $platform->approveAdmin(Auth::guard('platform')->id(), $request->input('otp'), $approval, Enrolment::hash($token));
        if (! $result['ok']) {
            return $this->refuse($request, $result);
        }

        return response()->view('pages.enrolment-link', ['link' => Enrolment::link($token), 'email' => $result['email']]);
    }
}

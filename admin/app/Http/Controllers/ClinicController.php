<?php

namespace App\Http\Controllers;

use App\Support\Code;
use App\Support\Platform;
use App\Support\Refusal;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

final class ClinicController
{
    private function clinicUrl(string $org): string
    {
        return route('filament.admin.pages.clinic', ['org' => $org]);
    }

    private function refuse(Request $request, string $org, array $result)
    {
        if (($result['all_sessions_ended'] ?? false) || $result['reason'] === 'session_invalid') {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            return redirect()->route('filament.admin.auth.login')->withErrors(['auth' => Refusal::message($result)]);
        }
        return redirect($this->clinicUrl($org))->withErrors(['auth' => Refusal::message($result)]);
    }

    public function state(Request $request, Platform $platform, string $org)
    {
        abort_unless(preg_match('/^[0-9a-fA-F]{8}-(?:[0-9a-fA-F]{4}-){3}[0-9a-fA-F]{12}$/D', $org), 404);
        $result = $platform->setOrgDisabled(Auth::guard('platform')->id(), $request->input('otp'), $org,
            $request->input('disabled'), $request->input('reason'));
        if (! $result['ok']) return $this->refuse($request, $org, $result);

        return redirect()->route('filament.admin.pages.clinic', ['org' => $org])->with('notice', $request->input('disabled') === '1' ? 'اتوقفت العيادة' : 'اشتغلت العيادة');
    }

    public function addPractitioner(Request $request, Platform $platform, string $org)
    {
        abort_unless(Str::isUuid($org), 404);
        $result = $platform->addPractitioner(Auth::guard('platform')->id(), $request->input('otp'), [
            'id' => (string) Str::uuid(),
            'org_id' => $org,
            'full_name' => $request->input('full_name'),
            'title' => $request->input('title'),
            'syndicate_number' => $request->input('syndicate_number'),
            'location_ids' => $request->input('location_ids', []),
            'audit_id' => (string) Str::uuid(),
        ]);
        if (! $result['ok']) {
            if (($result['all_sessions_ended'] ?? false) || $result['reason'] === 'session_invalid') {
                $request->session()->invalidate();
                $request->session()->regenerateToken();
                return redirect()->route('filament.admin.auth.login')->withErrors(['auth' => Refusal::practitionerMessage($result)]);
            }
            return redirect($this->clinicUrl($org))->withErrors(['auth' => Refusal::practitionerMessage($result)]);
        }

        return redirect($this->clinicUrl($org))->with('notice', 'اتضاف الطبيب');
    }

    public function setPractitionerActive(Request $request, Platform $platform, string $org, string $practitioner)
    {
        abort_unless(Str::isUuid($org) && Str::isUuid($practitioner), 404);
        abort_unless($this->belongsToClinic($platform, $org, 'practitioners', $practitioner), 404);
        $active = match ($request->input('active')) {
            '1' => true,
            '0' => false,
            default => null,
        };
        $result = $platform->setPractitionerActive(Auth::guard('platform')->id(), $request->input('otp'),
            $practitioner, $active);
        if (! $result['ok']) {
            if (($result['all_sessions_ended'] ?? false) || $result['reason'] === 'session_invalid') {
                $request->session()->invalidate();
                $request->session()->regenerateToken();
                return redirect()->route('filament.admin.auth.login')
                    ->withErrors(['auth' => Refusal::practitionerStateMessage($result)]);
            }
            return redirect($this->clinicUrl($org))
                ->withErrors(['auth' => Refusal::practitionerStateMessage($result)]);
        }

        return redirect($this->clinicUrl($org))->with('notice', $active ? 'اشتغل الطبيب' : 'اتوقف الطبيب');
    }

    public function provision(Request $request, Platform $platform)
    {
        $code = Code::generate();
        $result = $platform->provisionOrganization(Auth::guard('platform')->id(), $request->input('otp'), [
            'org_name' => $request->input('org_name'),
            'org_specialty' => $request->input('org_specialty'),
            'location_name' => $request->input('location_name'),
            'location_address' => $request->input('location_address'),
            'location_phone' => $request->input('location_phone'),
            'practitioner_full_name' => $request->input('practitioner_full_name'),
            'practitioner_title' => $request->input('practitioner_title'),
            'practitioner_syndicate_number' => $request->input('practitioner_syndicate_number'),
            'owner_name' => $request->input('owner_name'),
            'owner_phone' => $request->input('owner_phone'),
            'activation_code_hash' => Code::hash($code),
        ]);
        if (! $result['ok']) {
            if (($result['all_sessions_ended'] ?? false) || $result['reason'] === 'session_invalid') {
                $request->session()->invalidate();
                $request->session()->regenerateToken();
                return redirect()->route('filament.admin.auth.login')->withErrors(['auth' => Refusal::message($result)]);
            }
            return redirect()->route('filament.admin.pages.new-clinic')->withErrors(['auth' => Refusal::message($result)]);
        }

        return response()->view('pages.minted-code', ['org' => $result['id'], 'code' => $code]);
    }

    public function revoke(Request $request, Platform $platform, string $org, string $device)
    {
        abort_unless(Str::isUuid($org) && Str::isUuid($device), 404);
        abort_unless($this->belongsToClinic($platform, $org, 'devices', $device, 'device.revoke'), 404);
        $result = $platform->revokeDevice(Auth::guard('platform')->id(), $request->input('otp'), $device);
        if (! $result['ok']) return $this->refuse($request, $org, $result);
        return redirect($this->clinicUrl($org))->with('notice', 'اتلغى الجهاز');
    }

    public function requestCode(Request $request, Platform $platform, string $org)
    {
        abort_unless(Str::isUuid($org), 404);
        $session = Auth::guard('platform')->id();
        $approvals = $platform->orgApprovals($session, $org);
        if (! $approvals['ok']) return $this->refuse($request, $org, $approvals);
        $single = $approvals['active_admin_count'] < 2;
        $code = $single ? Code::generate() : null;
        $payload = [
            'approval_id' => (string) Str::uuid(), 'org_id' => $org,
            'location_id' => $request->input('location_id'), 'purpose' => $request->input('purpose'),
        ];
        if ($code !== null) $payload['code_hash'] = Code::hash($code);
        $result = $platform->requestCode($session, $request->input('otp'), $payload);
        if (! $result['ok']) return $this->refuse($request, $org, $result);
        if ($result['pending']) return redirect($this->clinicUrl($org))->with('notice', 'طلب الكود مستني موافقة مسؤول تاني');
        return response()->view('pages.minted-code', ['org' => $org, 'code' => $code]);
    }

    public function approveCode(Request $request, Platform $platform, string $org, string $approval)
    {
        abort_unless(Str::isUuid($org) && Str::isUuid($approval), 404);
        abort_unless($this->belongsToClinic($platform, $org, 'approvals', $approval, 'code.mint_approve'), 404);
        $code = Code::generate();
        $result = $platform->approveCode(Auth::guard('platform')->id(), $request->input('otp'), $approval, Code::hash($code));
        if (! $result['ok']) return $this->refuse($request, $org, $result);
        return response()->view('pages.minted-code', ['org' => $org, 'code' => $code]);
    }

    /**
     * The device, doctor or code approval an action names belongs to the
     * clinic whose page it was sent from. The platform functions act on any
     * clinic's row by its id; without this a crafted link could revoke or
     * stop another clinic's device or doctor, or mint a code for another
     * clinic while the page names this one. Read through the same reader
     * functions the clinic page uses, before any step-up code is spent. A
     * refused device or approval is recorded in the admin log, as the
     * functions record an unknown target.
     */
    private function belongsToClinic(Platform $platform, string $org, string $kind, string $id, ?string $action = null): bool
    {
        $session = Auth::guard('platform')->id();
        $rows = match ($kind) {
            'devices' => ($result = $platform->orgDevices($session, $org))['ok'] ? $result['devices'] : [],
            'approvals' => ($result = $platform->orgApprovals($session, $org))['ok'] ? $result['approvals'] : [],
            'practitioners' => ($result = $platform->orgDetail($session, $org))['ok'] ? $result['org']['practitioners'] : [],
        };

        $belongs = in_array(strtolower($id), array_map(fn (array $row) => strtolower((string) $row['id']), $rows), true);
        if (! $belongs && $action !== null) {
            $platform->refusal($session, $action, 'not_found', $id);
        }

        return $belongs;
    }
}

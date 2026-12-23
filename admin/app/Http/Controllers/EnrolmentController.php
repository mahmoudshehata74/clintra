<?php

namespace App\Http\Controllers;

use App\Support\Enrolment;
use App\Support\Platform;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * The new admin's side of the one-time link, without a session: the page
 * reads the token from the URL fragment and posts it; the panel sends only
 * its hash. Step 1 shows the TOTP seed to enrol (generated and kept
 * encrypted by the database), step 2 sets the chosen password once the
 * authenticator's code matches, and shows the recovery codes once.
 */
final class EnrolmentController
{
    public function show()
    {
        return response()->view('pages.enrol', ['stage' => 'token']);
    }

    public function start(Request $request, Platform $platform)
    {
        $token = $this->token($request);
        $result = $platform->enrolmentBegin(Enrolment::hash($token), $request->ip(), $this->agent($request));
        if (! $result['ok']) {
            return response()->view('pages.enrol', ['stage' => 'refused', 'error' => Refusal::enrolMessage($result)]);
        }

        return response()->view('pages.enrol', $this->form($token, $result));
    }

    public function complete(Request $request, Platform $platform)
    {
        $token = $this->token($request);
        $password = $request->input('password');
        $otp = $request->input('otp');
        if (! is_string($password) || ! is_string($otp) || $password !== $request->input('password_confirmation')) {
            $begin = $platform->enrolmentBegin(Enrolment::hash($token), $request->ip(), $this->agent($request));
            if (! $begin['ok']) {
                return response()->view('pages.enrol', ['stage' => 'refused', 'error' => Refusal::enrolMessage($begin)]);
            }

            return response()->view('pages.enrol', $this->form($token, $begin) + ['error' => 'كلمتين السر مش زي بعض']);
        }
        $result = $platform->enrolmentComplete(Enrolment::hash($token), $password, $otp, $request->ip(), $this->agent($request));
        if ($result['ok']) {
            return response()->view('pages.enrol', ['stage' => 'done', 'email' => $result['email'], 'codes' => $result['recovery_codes']]);
        }
        if (in_array($result['reason'], ['step_up_failed', 'invalid_payload'], true)) {
            $begin = $platform->enrolmentBegin(Enrolment::hash($token), $request->ip(), $this->agent($request));
            if ($begin['ok']) {
                return response()->view('pages.enrol', $this->form($token, $begin) + ['error' => Refusal::enrolMessage($result)]);
            }
            $result = $begin;
        }

        return response()->view('pages.enrol', ['stage' => 'refused', 'error' => Refusal::enrolMessage($result)]);
    }

    private function token(Request $request): string
    {
        $token = $request->input('token');

        return is_string($token) ? mb_substr(trim($token), 0, 200) : '';
    }

    private function agent(Request $request): string
    {
        return mb_substr($request->userAgent() ?? '', 0, 400);
    }

    private function form(string $token, array $begin): array
    {
        $secret = Enrolment::base32(hex2bin($begin['secret']));
        $uri = Enrolment::otpauth($begin['email'], $secret);

        return ['stage' => 'form', 'token' => $token, 'name' => $begin['name'], 'email' => $begin['email'],
            'secret' => $secret, 'qr' => Enrolment::qrDataUri($uri), 'expires_at' => $begin['expires_at']];
    }
}

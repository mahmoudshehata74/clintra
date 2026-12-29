<?php

namespace App\Support;

use DateTimeImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class Platform
{
    private const SIGNATURES = [
        'admin_whoami' => ['uuid'], 'admin_login' => ['jsonb'], 'admin_logout' => ['uuid'],
        'admin_log_page' => ['uuid', 'jsonb'], 'admin_change_password' => ['jsonb'], 'admin_log_refusal' => ['jsonb'],
        'admin_org_figures' => ['uuid', 'date', 'date', 'uuid'], 'admin_org_detail' => ['uuid', 'uuid'], 'admin_org_attachment_usage' => ['uuid', 'uuid'],
        'admin_org_review_usage' => ['uuid', 'uuid'],
        'admin_org_message_usage' => ['uuid', 'uuid'],
        'admin_set_message_settings' => ['uuid', 'text', 'uuid', 'boolean', 'boolean', 'boolean', 'integer', 'uuid', 'boolean'],
        'admin_set_review_settings' => ['uuid', 'text', 'uuid', 'text', 'integer', 'boolean', 'uuid'],
        'admin_org_names' => ['uuid', 'uuid[]'], 'admin_org_list' => ['uuid'],
        'admin_set_org_disabled' => ['uuid', 'text', 'uuid', 'boolean', 'text', 'uuid'],
        'admin_org_devices' => ['uuid', 'uuid'], 'admin_org_approvals' => ['uuid', 'uuid'],
        'admin_revoke_device' => ['uuid', 'text', 'uuid', 'uuid', 'uuid'],
        'admin_request_code' => ['uuid', 'text', 'jsonb', 'uuid'],
        'admin_approve_code' => ['uuid', 'text', 'uuid', 'uuid', 'text', 'uuid'],
        'admin_open_support_session' => ['uuid', 'text', 'jsonb', 'uuid'],
        'admin_add_practitioner' => ['uuid', 'text', 'jsonb', 'uuid'],
        'admin_provision_organization' => ['uuid', 'text', 'jsonb', 'uuid'],
        'admin_set_practitioner_active' => ['uuid', 'text', 'uuid', 'uuid', 'boolean', 'uuid'],
        'admin_admin_list' => ['uuid'], 'admin_create_admin' => ['uuid', 'text', 'jsonb', 'uuid'],
        'admin_approve_admin' => ['uuid', 'text', 'uuid', 'text', 'uuid'],
        'admin_enrolment_begin' => ['jsonb'], 'admin_enrolment_complete' => ['jsonb'],
        'admin_encrypt_totp_seeds' => [], 'admin_totp_key_check' => [],
    ];

    /** PANEL_TOTP_KEY: 32 random bytes, base64. */
    public const KEY_PATTERN = '/^[A-Za-z0-9+\/]{43}=$/D';

    public function whoami(?string $session): array
    {
        return $this->call('admin_whoami', [$session]);
    }

    public function login(array $payload): array
    {
        return $this->call('admin_login', [$payload]);
    }

    public function logout(string $session): array
    {
        return $this->call('admin_logout', [$session]);
    }

    public function logs(string $session, array $filters): array
    {
        return $this->call('admin_log_page', [$session, (object) $filters]);
    }

    public function changePassword(array $payload): array
    {
        return $this->call('admin_change_password', [$payload]);
    }

    public function refusal(?string $session, string $action, string $reason): array
    {
        return $this->call('admin_log_refusal', [[
            'session_id' => $session ?? (string) Str::uuid(), 'action' => $action,
            'reason' => $reason, 'log_id' => (string) Str::uuid(), 'target_id' => null,
        ]]);
    }

    public function orgList(string $session): array
    {
        return $this->call('admin_org_list', [$session]);
    }

    public function orgNames(string $session, array $ids): array
    {
        // IDs originate in the locked result of admin_log_page; the array is bound, never SQL text.
        return $this->call('admin_org_names', [$session, '{'.implode(',', $ids).'}']);
    }

    public function orgDetail(string $session, string $org): array
    {
        return $this->call('admin_org_detail', [$session, $org]);
    }

    /** The bytes of the clinic's stored attachments (P7), for its quota line. */
    public function orgAttachmentUsage(string $session, string $org): array
    {
        return $this->call('admin_org_attachment_usage', [$session, $org]);
    }

    /** The clinic's review mode and cap, and this month's count and tokens (P10); never content. */
    public function orgReviewUsage(string $session, string $org): array
    {
        return $this->call('admin_org_review_usage', [$session, $org]);
    }

    /** The clinic's review mode and monthly cap; turning it on needs the confirmation (AI.md, "Data"). */
    public function setReviewSettings(string $session, mixed $otp, string $org, mixed $mode, mixed $cap, mixed $confirmed): array
    {
        return $this->call('admin_set_review_settings', [$session, is_string($otp) ? $otp : null, $org,
            is_string($mode) ? $mode : null, is_string($cap) && preg_match('/^[0-9]{1,6}$/D', $cap) ? (int) $cap : null,
            $confirmed === '1' ? 'true' : 'false', (string) Str::uuid()]);
    }

    /** The clinic's automatic-message switches and cap, and this month's messages sent (P9); never content. */
    public function orgMessageUsage(string $session, string $org): array
    {
        return $this->call('admin_org_message_usage', [$session, $org]);
    }

    /** $turn: the live turn's automatic messages (TURN.md part 4); null leaves them as they are. */
    public function setMessageSettings(string $session, mixed $otp, string $org, mixed $enabled, mixed $confirmation, mixed $reminder, mixed $cap, mixed $turn = null): array
    {
        $flag = fn (mixed $value) => match ($value) { '1' => 'true', '0' => 'false', default => null };

        return $this->call('admin_set_message_settings', [$session, is_string($otp) ? $otp : null, $org, $flag($enabled), $flag($confirmation),
            $flag($reminder), is_string($cap) && preg_match('/^[0-9]{1,6}$/D', $cap) ? (int) $cap : null, (string) Str::uuid(), $flag($turn)]);
    }

    public function orgDevices(string $session, string $org): array
    {
        return $this->call('admin_org_devices', [$session, $org]);
    }

    public function orgApprovals(string $session, string $org): array
    {
        return $this->call('admin_org_approvals', [$session, $org]);
    }

    /** $org is the clinic the page is for: a device of any other clinic is unknown. */
    public function revokeDevice(string $session, mixed $otp, string $org, string $device): array
    {
        return $this->call('admin_revoke_device', [$session, is_string($otp) ? $otp : null, $org, $device, (string) Str::uuid()]);
    }

    public function requestCode(string $session, mixed $otp, array $payload): array
    {
        return $this->call('admin_request_code', [$session, is_string($otp) ? $otp : null, $payload, (string) Str::uuid()]);
    }

    /** $org is the clinic the page is for: an approval of any other clinic is unknown. */
    public function approveCode(string $session, mixed $otp, string $org, string $approval, string $hash): array
    {
        return $this->call('admin_approve_code', [$session, is_string($otp) ? $otp : null, $org, $approval, $hash, (string) Str::uuid()]);
    }

    public function openSupport(string $session, mixed $otp, string $codeHash, string $deviceId, string $exchangeHash): array
    {
        return $this->call('admin_open_support_session', [$session, is_string($otp) ? $otp : null,
            ['code_hash' => $codeHash, 'device_id' => $deviceId, 'exchange_hash' => $exchangeHash], (string) Str::uuid()]);
    }

    public function addPractitioner(string $session, mixed $otp, array $payload): array
    {
        return $this->call('admin_add_practitioner', [$session, is_string($otp) ? $otp : null,
            $payload, (string) Str::uuid()]);
    }

    public function provisionOrganization(string $session, mixed $otp, array $payload): array
    {
        return $this->call('admin_provision_organization', [$session, is_string($otp) ? $otp : null,
            $payload, (string) Str::uuid()]);
    }

    /** $org is the clinic the page is for: a doctor of any other clinic is unknown. */
    public function setPractitionerActive(string $session, mixed $otp, string $org, string $practitioner, ?bool $active): array
    {
        return $this->call('admin_set_practitioner_active', [$session, is_string($otp) ? $otp : null,
            $org, $practitioner, $active === null ? null : ($active ? 'true' : 'false'), (string) Str::uuid()]);
    }

    public function setOrgDisabled(string $session, mixed $otp, string $org, mixed $disabled, mixed $reason): array
    {
        return $this->call('admin_set_org_disabled', [$session, is_string($otp) ? $otp : null, $org,
            match ($disabled) { '1' => 'true', '0' => 'false', default => null },
            is_string($reason) ? $reason : null, (string) Str::uuid()]);
    }

    public function adminList(string $session): array
    {
        return $this->call('admin_admin_list', [$session]);
    }

    /** $tokenHash only while fewer than two admins are enrolled; otherwise the request waits for approval. */
    public function createAdmin(string $session, mixed $otp, mixed $email, mixed $name, ?string $tokenHash): array
    {
        $payload = ['request_id' => (string) Str::uuid(), 'email' => $email, 'name' => $name];
        if ($tokenHash !== null) {
            $payload['token_hash'] = $tokenHash;
        }

        return $this->call('admin_create_admin', [$session, is_string($otp) ? $otp : null, $payload, (string) Str::uuid()]);
    }

    public function approveAdmin(string $session, mixed $otp, string $request, string $tokenHash): array
    {
        return $this->call('admin_approve_admin', [$session, is_string($otp) ? $otp : null, $request, $tokenHash, (string) Str::uuid()]);
    }

    public function enrolmentBegin(string $tokenHash, ?string $ip, string $userAgent): array
    {
        return $this->call('admin_enrolment_begin', [['token_hash' => $tokenHash, 'ip' => $ip,
            'user_agent' => $userAgent, 'log_id' => (string) Str::uuid()]]);
    }

    public function enrolmentComplete(string $tokenHash, string $password, string $otp, ?string $ip, string $userAgent): array
    {
        return $this->call('admin_enrolment_complete', [['token_hash' => $tokenHash, 'password' => $password, 'otp' => $otp,
            'ip' => $ip, 'user_agent' => $userAgent, 'log_id' => (string) Str::uuid()]]);
    }

    public function encryptTotpSeeds(): int
    {
        return $this->call('admin_encrypt_totp_seeds', []);
    }

    /** @return array{encrypted: int, readable: int, clear: int} */
    public function totpKeyCheck(): array
    {
        return $this->call('admin_totp_key_check', []);
    }

    public function figures(string $session, mixed $from = null, mixed $to = null): array
    {
        $dates = array_map(self::databaseDate(...), [$from, $to]);
        // A non-finite date reaches the function's logged refusal path; a malformed cast would not.
        $rows = $this->call('admin_org_figures', [$session, ...$dates, (string) Str::uuid()]);
        $identity = null;
        if ($rows === []) {
            $identity = $this->whoami($session);
            if (! $identity['ok']) {
                return $identity;
            }
            if ($identity['must_change_password']) {
                return ['ok' => false, 'reason' => 'password_change_required'];
            }
        }
        if (in_array('infinity', $dates, true)) {
            return ['ok' => false, 'reason' => 'invalid_payload'];
        }
        $end = new DateTimeImmutable($dates[1] ?? date('Y-m-d'));
        $start = $dates[0] === null ? $end->modify('-29 days') : new DateTimeImmutable($dates[0]);
        if ($start > $end || $start->diff($end)->days > 365) {
            return ['ok' => false, 'reason' => 'invalid_payload'];
        }

        return ['ok' => true, 'rows' => $rows];
    }

    private static function databaseDate(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (! is_string($value) || ! preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $value) || str_starts_with($value, '0000-')) {
            return 'infinity';
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $date && $date->format('Y-m-d') === $value ? $value : 'infinity';
    }

    private function call(string $function, array $arguments): mixed
    {
        $key = config('panel.totp_key');
        if (! is_string($key) || ! preg_match(self::KEY_PATTERN, $key)) {
            // Never names the value: a malformed key may still be most of the real one.
            throw new \RuntimeException('PANEL_TOTP_KEY is missing or malformed.');
        }
        $casts = implode(',', array_map(fn ($type) => '?::'.$type, self::SIGNATURES[$function]));
        $bindings = array_map(fn ($value) => is_array($value) || is_object($value) ? json_encode($value, JSON_THROW_ON_ERROR) : $value, $arguments);
        $sql = $function === 'admin_org_figures'
            ? "SELECT coalesce(jsonb_agg(f),'[]'::jsonb) AS result FROM platform.admin_org_figures($casts) f"
            : 'SELECT platform.'.$function.'('.$casts.') AS result';
        try {
            // The key is a bound, transaction-local setting: it is never SQL text and ends with the call.
            $result = DB::transaction(function () use ($key, $sql, $bindings) {
                DB::selectOne("SELECT set_config('clintra.totp_key', ?, true)", [$key]);

                return DB::selectOne($sql, $bindings)->result;
            });

            return json_decode($result, true, flags: JSON_THROW_ON_ERROR);
        } catch (QueryException $exception) {
            if ($exception->getCode() === '22023') {
                return ['ok' => false, 'reason' => 'invalid_payload'];
            }
            // Bound credentials and the key must not be included in an exception chain or application log.
            throw new \RuntimeException('The panel database is unavailable (SQLSTATE '.$exception->getCode().').');
        }
    }
}

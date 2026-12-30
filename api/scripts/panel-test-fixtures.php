<?php

// Test-only API-side fixture process. The panel receives none of these credentials.
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require __DIR__.'/../vendor/autoload.php';
$app = require __DIR__.'/../bootstrap/app.php';
$app->loadEnvironmentFrom('.env.testing');

try {
    // Inside the try: a bootstrap failure (TestingDatabaseGuard refusing a
    // database other than clintra_test) must exit non-zero, not be printed
    // by the framework's handler with exit status 0.
    $app->make(Kernel::class)->bootstrap();
    $db = DB::connection('pgsql_owner');
    $fx = DB::connection('pgsql_fixtures');
    foreach ([$db, $fx] as $connection) {
        if ($connection->getConfig('database') !== 'clintra_test') {
            throw new RuntimeException('Panel fixtures require clintra_test.');
        }
        if ($connection->selectOne('SELECT current_database() AS name')->name !== 'clintra_test') {
            throw new RuntimeException('Panel fixtures require clintra_test.');
        }
    }
    // The panel's test key: seeds are written and read encrypted, as the panel does.
    $totpKey = getenv('PANEL_TOTP_KEY');
    if (! is_string($totpKey) || ! preg_match('/^[A-Za-z0-9+\/]{43}=$/D', $totpKey)) {
        throw new RuntimeException('Panel fixtures require PANEL_TOTP_KEY (the panel test key).');
    }
    $command = $argv[1] ?? '';
    $id = $argv[2] ?? '';
    $commands = ['create', 'clinic', 'b5', 'support-code', 'solo', 'restore', 'expire-approval', 'log-row', 'otp', 'otp-at', 'wrong-otp', 'idle', 'expired', 'inactive', 'retire', 'sessions', 'org-state', 'inspect-registration', 'find-admin', 'expire-enrolment', 'enrolment'];
    if (! in_array($command, $commands, true)) {
        throw new RuntimeException('Unknown fixture command.');
    }
    $admin = null;
    if ($command !== 'create') {
        if (! Str::isUuid($id)) {
            throw new RuntimeException('Unknown panel fixture.');
        }
        $admin = $db->table('platform.admin_users')->where('id', $id)->first();
        if (! $admin || ! preg_match('/^b[34]-[0-9a-f-]{36}@example\.invalid$/D', $admin->email)) {
            throw new RuntimeException('Only b3-/b4- fixture accounts are allowed.');
        }
    }
    $extra = ($argv[3] ?? '') === '' ? '{}' : $argv[3];
    if ($command === 'create') {
        $id = (string) Str::uuid();
        $email = 'b4-'.$id.'@example.invalid';
        $password = 'Panel-fixture-password-123';
        $secret = '12345678901234567890';
        $recovery = 'recovery-'.Str::uuid();
        $session = (string) Str::uuid();
        $org = (string) Str::uuid();
        $orgName = 'عيادة التجربة '.substr($id, 0, 8);
        $must = ($argv[2] ?? '') === 'must' ? 'true' : 'false';
        $db->transaction(function () use ($db, $totpKey, $id, $email, $password, $secret, $must) {
            $db->selectOne("SELECT set_config('clintra.totp_key', ?, true)", [$totpKey]);
            $db->insert("INSERT INTO platform.admin_users(id,email,name,password_hash,totp_secret_enc,must_change_password) VALUES (?::uuid,?,'مسؤول التجربة',platform_crypto.crypt(?,platform_crypto.gen_salt('bf',12)),platform.totp_encrypt(decode(?,'hex')),?::boolean)", [$id, $email, $password, bin2hex($secret), $must]);
        });
        $db->table('platform.admin_recovery_codes')->insert(['id' => (string) Str::uuid(), 'admin_user_id' => $id, 'code_hash' => hash('sha256', $recovery)]);
        $db->insert("INSERT INTO platform.admin_sessions(id,admin_user_id,expires_at,ip,user_agent) VALUES (?::uuid,?::uuid,now()+interval '8 hours','192.0.2.200','Panel fixture')", [$session, $id]);
        $fx->table('organizations')->insert(['id' => $org, 'name' => $orgName, 'plan_tier' => 'small', 'created_at' => now()->toIso8601String()]);
        $logIds = [];
        foreach (['org.disable', 'org.enable', 'org.disable', 'org.enable'] as $action) {
            $logId = (string) Str::uuid();
            $logIds[] = $logId;
            $db->table('platform.admin_log')->insert(['id' => $logId, 'admin_user_id' => $id, 'org_id' => $org, 'action' => $action,
                'succeeded' => true, 'detail' => json_encode(['fixture' => '<script>alert(1)</script>'], JSON_THROW_ON_ERROR)]);
        }
        $result = compact('id', 'email', 'password', 'secret', 'recovery', 'session', 'org', 'orgName', 'logIds');
    } else {
        $org = $db->table('platform.admin_log')->where('admin_user_id', $id)->whereNotNull('org_id')->orderBy('seq')->value('org_id');
        $result = ['ok' => true];
        if ($command === 'clinic' || $command === 'b5') {
            $payload = json_decode($extra, true, flags: JSON_THROW_ON_ERROR);
            if (isset($payload['name'])) {
                $fx->table('organizations')->where('id', $org)->update(['name' => $payload['name']]);
            }
            $location = $fx->table('locations')->where('org_id', $org)->value('id');
            if ($location) {
                if (isset($payload['location'])) {
                    $fx->table('locations')->where('id', $location)->update(['name' => $payload['location']]);
                }
            } else {
                $location = (string) Str::uuid();
                $specialty = (string) Str::uuid();
                $doctor = (string) Str::uuid();
                $user = (string) Str::uuid();
                $member = (string) Str::uuid();
                $patient = (string) Str::uuid();
                $invoice = (string) Str::uuid();
                $fx->table('locations')->insert(['id' => $location, 'org_id' => $org, 'name' => $payload['location'] ?? 'فرع التجربة', 'address' => 'Fixture', 'phone' => 'fixture', 'is_active' => true]);
                $fx->table('specialty_templates')->insert(['id' => $specialty, 'org_id' => $org, 'key' => 'b4-'.$id, 'name' => 'Fixture', 'generation' => 'none', 'pricing_mode' => 'per_item', 'unit_label' => 'unit', 'provider_label' => 'provider']);
                $fx->table('practitioners')->insert(['id' => $doctor, 'org_id' => $org, 'full_name' => 'Fixture', 'specialty_id' => $specialty, 'title' => 'Dr.', 'is_active' => true]);
                $fx->table('users')->insert(['id' => $user, 'org_id' => $org, 'full_name' => 'Fixture', 'phone' => 'b4-'.$id, 'is_active' => true]);
                $fx->table('memberships')->insert(['id' => $member, 'user_id' => $user, 'org_id' => $org, 'role' => 'assistant', 'location_scope' => 'all', 'practitioner_scope' => 'all', 'pin_hash' => 'fixture', 'pin_salt' => 'fixture', 'is_active' => true]);
                $fx->table('patients')->insert(['id' => $patient, 'org_id' => $org, 'full_name' => 'Fixture', 'created_at' => now()->toIso8601String()]);
                $fx->table('invoices')->insert(['id' => $invoice, 'org_id' => $org, 'location_id' => $location, 'number' => 1, 'series' => 1, 'issued_year' => 2026,
                    'patient_id' => $patient, 'practitioner_id' => $doctor, 'total' => 12345, 'paid' => 10001, 'status' => 'partial', 'issued_at' => '2026-07-01T00:00:00+03:00']);
                $fx->table('payments')->insert(['id' => (string) Str::uuid(), 'invoice_id' => $invoice, 'location_id' => $location, 'series' => 1, 'receipt_number' => 'B4-1',
                    'amount' => 10001, 'method' => 'cash', 'after_close' => false, 'created_by' => $member, 'created_at' => '2026-07-01T23:59:59+03:00']);
            }
            if ($command === 'b5') {
                $member = $fx->table('memberships')->where('org_id', $org)->value('id');
                $fx->table('memberships')->where('id', $member)->update(['role' => 'owner']);
                $device = $fx->table('device')->where('org_id', $org)->value('id');
                if (! $device) {
                    $device = (string) Str::uuid();
                    $fx->table('device')->insert(['id' => $device, 'org_id' => $org, 'location_id' => $location,
                        'membership_id' => $member, 'registered_at' => now()->toIso8601String(), 'series' => 1]);
                }
                $result = compact('org', 'location', 'device');
            } else {
                $result = compact('org', 'location');
            }
        } elseif ($command === 'support-code') {
            $payload = json_decode($extra, true, flags: JSON_THROW_ON_ERROR);
            $location = $fx->table('locations')->where('org_id', $org)->value('id');
            $owner = $fx->table('memberships')->where('org_id', $org)->where('role', 'owner')->value('id');
            if (! $location || ! $owner) throw new RuntimeException('Support fixture requires the B5 clinic fixture.');
            $code = \App\Support\ActivationCode::generate();
            $codeId = (string) Str::uuid();
            $purpose = ($payload['case'] ?? '') === 'wrong_purpose' ? 'device' : 'support';
            $fx->table('activation_codes')->insert(['id' => $codeId, 'org_id' => $org, 'location_id' => $location,
                'code_hash' => hash('sha256', $code), 'purpose' => $purpose,
                'support_hours' => $purpose === 'support' ? 24 : null,
                'include_clinical' => $purpose === 'support' ? false : null,
                'created_by_membership_id' => $purpose === 'support' ? $owner : null,
                'expires_at' => ($payload['case'] ?? '') === 'expired' ? now()->subMinute()->toIso8601String() : now()->addHours(72)->toIso8601String(),
                'created_at' => now()->toIso8601String(),
                'used_at' => ($payload['case'] ?? '') === 'used' ? now()->toIso8601String() : null]);
            if (($payload['case'] ?? '') === 'org_disabled') $fx->table('organizations')->where('id', $org)->update(['disabled_at' => now()->toIso8601String(), 'disabled_reason' => 'Fixture']);
            if (($payload['case'] ?? '') === 'no_owner') $fx->table('memberships')->where('id', $owner)->update(['is_active' => false]);
            if (($payload['case'] ?? '') === 'support_active') {
                $activeCode = (string) Str::uuid();
                $fx->table('activation_codes')->insert(['id' => $activeCode, 'org_id' => $org, 'location_id' => $location,
                    'code_hash' => hash('sha256', \App\Support\ActivationCode::generate()), 'purpose' => 'support',
                    'support_hours' => 24, 'include_clinical' => false, 'created_by_membership_id' => $owner,
                    'expires_at' => now()->addHours(72)->toIso8601String(), 'created_at' => now()->toIso8601String()]);
                $fx->table('device')->insert(['id' => (string) Str::uuid(), 'org_id' => $org, 'location_id' => $location,
                    'membership_id' => $owner, 'registered_at' => now()->toIso8601String(), 'series' => null,
                    'kind' => 'support', 'expires_at' => now()->addHour()->toIso8601String(),
                    'include_clinical' => false, 'support_admin_name' => 'Fixture', 'support_code_id' => $activeCode]);
            }
            $result = compact('code', 'codeId');
        } elseif ($command === 'solo') {
            $others = $db->table('platform.admin_users')->where('is_active', true)->where('id', '<>', $id)->pluck('id')->all();
            $db->table('platform.admin_users')->whereIn('id', $others)->update(['is_active' => false]);
            $result = ['others' => $others];
        } elseif ($command === 'restore') {
            $others = json_decode($extra, true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($others) || count($others) > 10000 || array_filter($others, fn ($value) => ! is_string($value) || ! Str::isUuid($value))) {
                throw new RuntimeException('Invalid restoration IDs.');
            }
            $db->table('platform.admin_users')->whereIn('id', $others)->update(['is_active' => true]);
        } elseif ($command === 'expire-approval') {
            if (! Str::isUuid($extra)) throw new RuntimeException('Invalid approval ID.');
            $db->table('platform.admin_approvals')->where('id', $extra)->where('org_id', $org)->update(['expires_at' => now()->subSecond()->toIso8601String()]);
        } elseif ($command === 'log-row') {
            $payload = json_decode($extra, true, flags: JSON_THROW_ON_ERROR);
            $logId = (string) Str::uuid();
            $db->table('platform.admin_log')->insert(['id' => $logId, 'admin_user_id' => ($payload['anonymous'] ?? false) ? null : $id,
                'org_id' => $org, 'action' => $payload['action'], 'succeeded' => $payload['succeeded'] ?? false, 'reason' => $payload['reason'] ?? null,
                'user_agent' => $payload['user_agent'] ?? null, 'detail' => json_encode((object) ($payload['detail'] ?? []), JSON_THROW_ON_ERROR)]);
            $result = ['id' => $logId];
        } elseif ($command === 'otp' || $command === 'otp-at' || $command === 'wrong-otp') {
            $secret = hex2bin($db->selectOne("SELECT encode(coalesce(totp_secret,platform_crypto.pgp_sym_decrypt_bytea(totp_secret_enc,?)),'hex') AS secret FROM platform.admin_users WHERE id=?", [$totpKey, $id])->secret);
            if ($command === 'otp-at') {
                $step = filter_var($argv[3] ?? null, FILTER_VALIDATE_INT);
                if ($step === false || $step < 1) {
                    throw new RuntimeException('otp-at requires a positive step.');
                }
            } else {
                $step = (int) $db->selectOne('SELECT floor(extract(epoch FROM now())/30) AS step')->step + (int) ($argv[3] ?? 0);
            }
            $otp = static function (int $counter) use ($secret): string {
                $digest = hash_hmac('sha1', pack('N2', intdiv($counter, 4294967296), $counter & 0xFFFFFFFF), $secret, true);
                $offset = ord($digest[19]) & 15;
                return sprintf('%06d', (unpack('N', substr($digest, $offset, 4))[1] & 0x7FFFFFFF) % 1000000);
            };
            $code = $otp($step);
            if ($command === 'wrong-otp') {
                $valid = array_map($otp, range($step - 2, $step + 2));
                $candidate = 0;
                while (in_array(sprintf('%06d', $candidate), $valid, true)) {
                    $candidate++;
                }
                $code = sprintf('%06d', $candidate);
            }
            $result = ['otp' => $code];
        } elseif ($command === 'idle') {
            $db->statement("UPDATE platform.admin_sessions SET last_seen_at=now()-interval '30 minutes' WHERE admin_user_id=? AND ended_at IS NULL", [$id]);
        } elseif ($command === 'expired') {
            $db->statement('UPDATE platform.admin_sessions SET expires_at=now() WHERE admin_user_id=? AND ended_at IS NULL', [$id]);
        } elseif (in_array($command, ['inactive', 'retire'], true)) {
            $db->table('platform.admin_users')->where('id', $id)->update(['is_active' => false]);
            $db->statement('UPDATE platform.admin_sessions SET ended_at=now() WHERE admin_user_id=? AND ended_at IS NULL', [$id]);
            if ($command === 'retire') {
                // Immutable log rows remain. Remove the fixture clinic and any
                // clinics this fixture admin provisioned through the panel.
                // A fixture without a clinic (an admin created in a test) must never match org_id IS NULL rows.
                $retiringOrgs = array_filter(array_unique(array_merge([$org], $db->table('platform.admin_log')
                    ->where('admin_user_id', $id)->where('action', 'org.provision')
                    ->where('succeeded', true)->whereNotNull('org_id')->pluck('org_id')->all())));
                foreach ($retiringOrgs as $retiringOrg) {
                    $db->table('platform.admin_approvals')->where('org_id', $retiringOrg)->delete();
                    $fx->table('audit_log')->where('org_id', $retiringOrg)->delete();
                    $fx->table('sync_ledger')->where('org_id', $retiringOrg)->delete();
                    $doctorIds = $fx->table('practitioners')->where('org_id', $retiringOrg)->pluck('id');
                    $fx->table('practitioner_locations')->whereIn('practitioner_id', $doctorIds)->delete();
                    $deviceIds = $fx->table('device')->where('org_id', $retiringOrg)->pluck('id')->all();
                    $db->table('platform.support_exchanges')->whereIn('device_id', $deviceIds)->delete();
                    // A clinic enforced from provisioning: the owner's account and sign-ins.
                    $credentialIds = $fx->table('member_credentials')->where('org_id', $retiringOrg)->pluck('id')->all();
                    $fx->table('proof_nonces')->whereIn('scope', [
                        ...array_map(fn (string $device) => 'device-nonce:'.$device, $deviceIds),
                        ...array_map(fn (string $credential) => 'person-nonce:'.$credential, $credentialIds),
                    ])->delete();
                    $fx->table('member_credentials')->where('org_id', $retiringOrg)->delete();
                    $fx->table('member_passwords')->where('org_id', $retiringOrg)->delete();
                    $fx->table('login_attempts')->where('org_id', $retiringOrg)->delete();
                    $fx->table('activation_codes')->where('org_id', $retiringOrg)->update(['used_by_device_id' => null]);
                    $fx->table('device')->where('org_id', $retiringOrg)->delete();
                    $fx->table('activation_codes')->where('org_id', $retiringOrg)->delete();
                    // The review switch a test set (P10).
                    $fx->table('clinic_review_settings')->where('org_id', $retiringOrg)->delete();
                    $fx->table('clinic_message_settings')->where('org_id', $retiringOrg)->delete();
                    $invoices = $fx->table('invoices')->where('org_id', $retiringOrg)->pluck('id');
                    $fx->table('payments')->whereIn('invoice_id', $invoices)->delete();
                    foreach (['invoices', 'memberships', 'practitioners', 'patients', 'locations', 'specialty_templates'] as $table) {
                        $fx->table($table)->where('org_id', $retiringOrg)->delete();
                    }
                    // Every user of the organization is its own (users.org_id).
                    $fx->table('users')->where('org_id', $retiringOrg)->delete();
                    // admin_log retains an org FK, so the empty organization
                    // row stays just as the original fixture's row did.
                }
            }
        } elseif ($command === 'find-admin') {
            // An admin a fixture created through the panel; tests give it a b4- address.
            $created = $db->table('platform.admin_users')->where('email', $extra)->first(['id', 'email', 'password_hash', 'created_by', 'approved_by', 'created_via']);
            if (! $created || ! preg_match('/^b4-[0-9a-f-]{36}@example\.invalid$/D', $created->email)) {
                throw new RuntimeException('Only b4- admins created in tests can be found.');
            }
            $result = ['id' => $created->id, 'pending' => $created->password_hash === null, 'created_by' => $created->created_by,
                'approved_by' => $created->approved_by, 'created_via' => $created->created_via];
        } elseif ($command === 'expire-enrolment' || $command === 'enrolment') {
            if (! Str::isUuid($extra)) throw new RuntimeException('Invalid admin ID.');
            if ($command === 'expire-enrolment') {
                $db->table('platform.admin_enrolments')->where('admin_user_id', $extra)->whereNull('used_at')
                    ->update(['expires_at' => now()->subSecond()->toIso8601String()]);
            }
            $result = ['links' => $db->table('platform.admin_enrolments')->where('admin_user_id', $extra)->orderBy('created_at')
                ->get(['token_hash', 'expires_at', 'used_at', 'failed_attempts'])->map(fn ($row) => (array) $row + ['has_seed' => false])->all()];
            foreach ($db->table('platform.admin_enrolments')->where('admin_user_id', $extra)->orderBy('created_at')->pluck('totp_secret_enc') as $index => $seed) {
                $result['links'][$index]['has_seed'] = $seed !== null;
            }
        } elseif ($command === 'sessions') {
            $result = ['sessions' => $db->table('platform.admin_sessions')->where('admin_user_id', $id)->get(['id', 'ended_at'])->toArray()];
        } elseif ($command === 'org-state') {
            $result = (array) $fx->table('organizations')->where('id', $org)->first(['disabled_at', 'disabled_reason']);
        } elseif ($command === 'inspect-registration') {
            $payload = json_decode($extra, true, flags: JSON_THROW_ON_ERROR);
            if (! Str::isUuid($payload['org'] ?? '') || ! is_string($payload['phone'] ?? null)
                || ! is_string($payload['code_hash'] ?? null)) throw new RuntimeException('Invalid registration probe.');
            $owner = $fx->table('memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')
                ->where('m.org_id', $payload['org'])->where('m.role', 'owner')
                ->first(['u.phone', 'u.full_name', 'm.pin_hash', 'm.pin_salt']);
            $code = $fx->table('activation_codes')->where('org_id', $payload['org'])
                ->where('code_hash', $payload['code_hash'])->first(['purpose', 'used_at', 'expires_at']);
            $result = ['owner_found' => $owner !== null, 'phone_matches' => $owner?->phone === $payload['phone'],
                'pin_empty' => $owner?->pin_hash === null && $owner?->pin_salt === null,
                'code_found' => $code !== null, 'code_purpose' => $code?->purpose,
                'code_unused' => $code?->used_at === null, 'code_live' => $code && $code->expires_at > now()->toIso8601String()];
            if (isset($payload['owner_name'])) $result['owner_name_matches'] = $owner?->full_name === $payload['owner_name'];
        }
    }
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage()."\n");
    exit(1);
}

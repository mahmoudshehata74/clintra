<?php

namespace App\Console\Commands;

use App\Support\AdminCliLog;
use App\Support\AdminEnrollment;
use App\Support\PanelTotpKey;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;

/**
 * Break-glass for an admin who lost their authenticator: a new TOTP seed and
 * ten new recovery codes, printed once; the old codes and every session end.
 * The password stays. Admins who still can sign in are helped from the panel.
 */
class ResetAdminTotp extends Command
{
    protected $signature = 'clintra:admin:reset-totp {email}';

    protected $description = 'Break-glass: gives an administrator a new TOTP seed and recovery codes, printed once';

    public function handle(PanelTotpKey $keys): int
    {
        $target = null;

        return AdminCliLog::run('cli.admin_totp_reset', function () use ($keys, &$target) {
            $email = strtolower(trim((string) $this->argument('email')));
            $db = DB::connection('pgsql_owner');
            $admin = $db->table('platform.admin_users')->where('email', $email)->where('is_active', true)
                ->whereNotNull('password_hash')->lockForUpdate()->first(['id']);
            if ($admin === null) {
                $this->error('No active, enrolled administrator uses that email.');

                return self::INVALID;
            }
            $target = $admin->id;
            $key = $keys->ask($this, 'PANEL_TOTP_KEY (hidden)');
            if ($key === null) {
                $this->error('Type the panel PANEL_TOTP_KEY (44 characters of base64).');

                return self::INVALID;
            }
            $secret = random_bytes(20);
            PanelTotpKey::guard(function () use ($db, $key, $admin, $secret) {
                PanelTotpKey::bind($db, $key);
                $db->update(<<<'SQL'
                    UPDATE platform.admin_users SET totp_secret=NULL,totp_secret_enc=platform.totp_encrypt(decode(?,'hex')),last_totp_step=NULL
                    WHERE id=?::uuid
                SQL, [bin2hex($secret), $admin->id]);
            });
            $db->update('UPDATE platform.admin_recovery_codes SET used_at=now() WHERE admin_user_id=?::uuid AND used_at IS NULL', [$admin->id]);
            $db->update('UPDATE platform.admin_sessions SET ended_at=now() WHERE admin_user_id=?::uuid AND ended_at IS NULL', [$admin->id]);
            $codes = [];
            for ($i = 0; $i < 10; $i++) {
                $code = bin2hex(random_bytes(16));
                $db->insert('INSERT INTO platform.admin_recovery_codes(id,admin_user_id,code_hash) VALUES (?::uuid,?::uuid,?)', [
                    (string) Uuid::uuid4(), $admin->id, hash('sha256', $code),
                ]);
                $codes[] = $code;
            }
            $uri = 'otpauth://totp/'.rawurlencode('Clintra:'.$email).'?secret='.AdminEnrollment::base32($secret)
                .'&issuer=Clintra&algorithm=SHA1&digits=6&period=30';
            $this->info("Administrator {$admin->id}: new TOTP seed; every session ended.");
            $this->warn('Give these to the administrator now; they are shown once.');
            $this->line('TOTP URI: '.$uri);
            $this->line('Recovery codes:');
            foreach ($codes as $code) {
                $this->line($code);
            }

            return self::SUCCESS;
        }, function () use (&$target) {
            return ['target_id' => $target];
        });
    }
}

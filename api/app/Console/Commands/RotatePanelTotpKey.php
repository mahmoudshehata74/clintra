<?php

namespace App\Console\Commands;

use App\Support\AdminCliLog;
use App\Support\PanelTotpKey;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Re-encrypts every admin TOTP seed (and the seeds of open enrolment links)
 * from the current PANEL_TOTP_KEY to a new one, in one transaction. Both keys
 * are read at hidden prompts, or as two lines of stdin from
 * deploy/rotate-panel-totp-key.sh, which then installs the new key for the
 * panel. Until the panel runs with the new key, its sign-ins fail.
 */
class RotatePanelTotpKey extends Command
{
    protected $signature = 'clintra:admin:rotate-totp-key';

    protected $description = 'Re-encrypts admin TOTP seeds from the current PANEL_TOTP_KEY to a new one';

    public function handle(PanelTotpKey $keys): int
    {
        $count = null;

        return AdminCliLog::run('cli.totp_key_rotate', function () use ($keys, &$count) {
            $current = $keys->ask($this, 'Current PANEL_TOTP_KEY (hidden)');
            $next = $keys->ask($this, 'New PANEL_TOTP_KEY (hidden)');
            if ($current === null || $next === null || $current === $next) {
                $this->error('Type the current key and a different new key (44 characters of base64 each).');

                return self::INVALID;
            }
            $db = DB::connection('pgsql_owner');
            $count = PanelTotpKey::guard(function () use ($db, $current, $next) {
                PanelTotpKey::bind($db, $current);
                PanelTotpKey::bind($db, $next, 'clintra.totp_key_next');

                return (int) $db->selectOne('SELECT platform.admin_rotate_totp_key() AS count')->count;
            });
            $this->info("Re-encrypted {$count} seeds. Install the new key as PANEL_TOTP_KEY for the panel now.");

            return self::SUCCESS;
        }, function () use (&$count) {
            return ['count' => $count];
        });
    }
}

<?php

namespace App\Console\Commands;

use App\Support\Platform;
use Illuminate\Console\Command;

/** deploy.sh, before the switch: refuses a PANEL_TOTP_KEY that does not decrypt the stored seeds. */
final class CheckTotpKey extends Command
{
    protected $signature = 'panel:check-totp-key';

    protected $description = 'Checks that PANEL_TOTP_KEY decrypts every stored admin TOTP seed';

    public function handle(Platform $platform): int
    {
        $check = $platform->totpKeyCheck();
        $this->line("Encrypted seeds: {$check['encrypted']}, readable with this key: {$check['readable']}, still in clear: {$check['clear']}.");
        if ($check['readable'] !== $check['encrypted']) {
            $this->error('PANEL_TOTP_KEY does not decrypt every stored seed; admins could not sign in with it.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}

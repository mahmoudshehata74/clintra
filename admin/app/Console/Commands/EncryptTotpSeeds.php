<?php

namespace App\Console\Commands;

use App\Support\Platform;
use Illuminate\Console\Command;

/** deploy.sh, after the switch: encrypts seeds still stored in clear with this panel's PANEL_TOTP_KEY. */
final class EncryptTotpSeeds extends Command
{
    protected $signature = 'panel:encrypt-totp-seeds';

    protected $description = 'Encrypts admin TOTP seeds still stored in clear with PANEL_TOTP_KEY';

    public function handle(Platform $platform): int
    {
        $this->info('Encrypted '.$platform->encryptTotpSeeds().' TOTP seeds.');

        return self::SUCCESS;
    }
}

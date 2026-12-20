<?php

namespace App\Console\Commands;

use App\Support\ActivationCode;
use App\Support\AdminCliLog;
use App\Support\EgyptianPhone;
use App\Support\PinHash;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * The install-team flow's backend (design reference screen 1) — provisions
 * the very first organization, since clintra_app and clintra_owner are both
 * fully RLS-bound and can never create one themselves (api/docs/rls.md's
 * "Provisioning: the one door into an empty database"). This command is
 * the install tool acting as a client, so — unlike the app at request
 * time — it generates every id itself and calls provision_organization()
 * once with all of them.
 *
 * The clinic starts with identity enforced: the owner chooses a username,
 * password and PIN on the clinic's first device (POST /api/auth/owner-setup),
 * so no PIN is asked here. --legacy provisions the older way — nothing
 * enforced, the owner's PIN set here — for an installation whose devices
 * still run an app that cannot set up an account.
 */
class ProvisionOrganization extends Command
{
    protected $signature = 'clintra:provision {--specialty=general : Clinic specialty key}
        {--legacy : Older mode: nothing enforced, the owner\'s PIN is set here}';

    protected $description = 'Provisions the first organization, location, owner user, practitioner, and owner membership';

    public function handle(): int
    {
        $this->adminLogContext = [];

        return AdminCliLog::run('cli.provision', fn () => $this->provision(), fn () => $this->adminLogContext);
    }

    private array $adminLogContext = [];

    private function provision(): int
    {
        $specialty = (string) $this->option('specialty');
        if (! in_array($specialty, [
            'general', 'dental', 'physiotherapy', 'dermatology', 'pediatrics', 'obgyn',
            'ophthalmology', 'ent', 'orthopedics', 'internal', 'cardiology', 'other',
        ], true)) {
            $this->error('Unknown clinic specialty.');

            return self::FAILURE;
        }

        $orgName = $this->ask('Organization name');
        $locationName = $this->ask('Location name');
        $locationAddress = $this->ask('Location address');
        $locationPhone = $this->promptForPhone('Location phone');

        $doctorFullName = $this->ask("Doctor's full name");
        $doctorPhone = $this->promptForPhone("Doctor's phone");

        $legacy = (bool) $this->option('legacy');
        $pinHash = null;
        $pinSalt = null;
        if ($legacy) {
            $pin = $this->promptForPin();
            $pinSalt = PinHash::generateSalt();
            $pinHash = PinHash::hash($pin, $pinSalt);
            unset($pin);
        }

        $specialtyId = $this->generalSpecialtyTemplateId();

        $activationCode = ActivationCode::generate();
        $activationCodeHash = ActivationCode::hash($activationCode);

        $orgId = (string) Str::uuid();

        $payload = [
            'org_id' => $orgId,
            'org_name' => $orgName,
            'org_specialty' => $specialty,
            'plan_tier' => 'small',
            'location_id' => (string) Str::uuid(),
            'location_name' => $locationName,
            'location_address' => $locationAddress,
            'location_phone' => $locationPhone,
            'location_org_id' => $orgId,
            'user_id' => (string) Str::uuid(),
            'user_full_name' => $doctorFullName,
            'user_phone' => $doctorPhone,
            'practitioner_id' => (string) Str::uuid(),
            'practitioner_title' => 'طبيب عام',
            'practitioner_org_id' => $orgId,
            'specialty_id' => $specialtyId,
            'practitioner_location_id' => (string) Str::uuid(),
            'membership_id' => (string) Str::uuid(),
            'membership_org_id' => $orgId,
            'role' => 'owner',
            'location_scope' => 'all',
            'practitioner_scope' => 'all',
            'pin_hash' => $pinHash,
            'pin_salt' => $pinSalt,
            'identity_enforced' => ! $legacy,
            'activation_code_id' => (string) Str::uuid(),
            'activation_code_hash' => $activationCodeHash,
            'activation_code_expires_at' => now()->addHours(ActivationCode::LIFETIME_HOURS)->toIso8601String(),
            'audit_organization_id' => (string) Str::uuid(),
            'audit_location_id' => (string) Str::uuid(),
            'audit_user_id' => (string) Str::uuid(),
            'audit_practitioner_id' => (string) Str::uuid(),
            'audit_practitioner_location_id' => (string) Str::uuid(),
            'audit_membership_id' => (string) Str::uuid(),
            'audit_activation_code_id' => (string) Str::uuid(),
        ];

        $this->adminLogContext = ['org_id' => $orgId, 'target_id' => $orgId];
        $row = DB::connection('pgsql_owner')->selectOne(
            'select provision_organization(?::jsonb) as result',
            [json_encode($payload, JSON_THROW_ON_ERROR)],
        );
        $result = json_decode($row->result, associative: true, flags: JSON_THROW_ON_ERROR);

        $this->newLine();
        $this->info('Organization provisioned.');
        $this->table(['field', 'id'], [
            ['organization_id', $result['organization_id']],
            ['location_id', $result['location_id']],
            ['user_id', $result['user_id'].($result['user_is_new'] ? ' (new)' : ' (existing — reused by phone)')],
            ['practitioner_id', $result['practitioner_id']],
            ['practitioner_location_id', $result['practitioner_location_id']],
            ['membership_id', $result['membership_id']],
        ]);

        $this->newLine();
        $this->warn('ACTIVATION CODE — shown once, write it down now:');
        $this->line("    {$activationCode}");
        $this->warn('Expires in '.ActivationCode::LIFETIME_HOURS.' hours. It will not be shown again — '.
            'use `php artisan clintra:mint-activation-code` to generate a new one if it is lost.');
        if (! $legacy) {
            $this->newLine();
            $this->line('The owner creates their account (username, password and PIN) on the clinic\'s first device, '.
                'right after activating it with this code. Be there with them.');
        }

        return self::SUCCESS;
    }

    /** Bounds every retry loop below — input that can never be gathered (a broken/non-interactive
     * terminal) must fail loudly instead of spinning forever re-asking the same question. */
    private const MAX_PROMPT_ATTEMPTS = 5;

    private function promptForPhone(string $label): string
    {
        for ($attempt = 1; $attempt <= self::MAX_PROMPT_ATTEMPTS; $attempt++) {
            $input = $this->ask($label);

            try {
                return EgyptianPhone::normalize((string) $input);
            } catch (InvalidArgumentException) {
                $this->error('That does not look like a valid Egyptian phone number — try again.');
            }
        }

        throw new \RuntimeException("Could not read a valid phone number for \"{$label}\" after ".self::MAX_PROMPT_ATTEMPTS.' attempts.');
    }

    private function promptForPin(): string
    {
        for ($attempt = 1; $attempt <= self::MAX_PROMPT_ATTEMPTS; $attempt++) {
            $pin = $this->secret('PIN (4 digits)');

            if (! is_string($pin) || ! preg_match('/^\d{4}$/', $pin)) {
                $this->error('The PIN must be exactly 4 digits.');

                continue;
            }

            $confirmation = $this->secret('Confirm PIN');

            if ($pin !== $confirmation) {
                $this->error('The PINs did not match — try again.');

                continue;
            }

            return $pin;
        }

        throw new \RuntimeException('Could not read a valid, confirmed 4-digit PIN after '.self::MAX_PROMPT_ATTEMPTS.' attempts.');
    }

    private function generalSpecialtyTemplateId(): string
    {
        $data = json_decode(
            file_get_contents(base_path('../contract/reference-data.json')),
            associative: true,
            flags: JSON_THROW_ON_ERROR,
        );

        $general = collect($data['specialty_templates'])->firstWhere('key', 'general');

        if ($general === null) {
            throw new \RuntimeException('contract/reference-data.json has no "general" specialty_templates row.');
        }

        return $general['id'];
    }
}

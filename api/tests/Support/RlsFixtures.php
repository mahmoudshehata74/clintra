<?php

namespace Tests\Support;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Fixture helpers for tests/Feature/Rls. Fixtures are inserted through the
 * clintra_fixtures connection (BYPASSRLS) — neither clintra_app (RLS via
 * ENABLE) nor clintra_owner (RLS via FORCE) can insert an organization
 * before any membership exists to grant RLS scope. Every assertion in the
 * tests that use this trait must still go through asApp()/asOwner(), never
 * fx() — see api/docs/rls.md.
 */
trait RlsFixtures
{
    /** @var array<string, list<string>> */
    private array $fixtureIds = [];

    private const CLEANUP_ORDER = [
        'attachment_files',
        'attachments',
        'device_audit_log',
        'audit_log',
        'sync_ledger',
        'follow_ups',
        'prescription_templates',
        'patient_clinical_profiles',
        'visits',
        'day_state',
        'membership_locations',
        'membership_practitioners',
        'activation_codes',
        'device',
        'memberships',
        'practitioners',
        'patients',
        'locations',
        'form_definitions',
        'specialty_templates',
        'users',
        'organizations',
    ];

    protected function fx(): Connection
    {
        return DB::connection('pgsql_fixtures');
    }

    protected function asApp(): Connection
    {
        return DB::connection('pgsql');
    }

    protected function asOwner(): Connection
    {
        return DB::connection('pgsql_owner');
    }

    /**
     * Runs $callback inside a transaction on $connection with
     * app.membership_id declared via set_config(..., true) — the same
     * mechanism App\Support\DatabaseSession uses, scoped to whichever
     * connection is passed so tests can target pgsql or pgsql_owner
     * independently of the app's own default connection.
     */
    protected function withMembership(Connection $connection, ?string $membershipId, Closure $callback): mixed
    {
        return $connection->transaction(function () use ($connection, $membershipId, $callback) {
            if ($membershipId !== null) {
                $connection->select("select set_config('app.membership_id', ?, true)", [$membershipId]);
            }

            return $callback($connection);
        });
    }

    /**
     * Every tracked table is cleaned up by its `id` column except the ones
     * named here — `sync_ledger`'s primary key is the identity `seq`, not
     * a client-generated `id`, so it's tracked (and cleaned up) by its
     * `op_id` instead, the one column a fixture actually controls.
     */
    private const CLEANUP_KEY_COLUMN = [
        'sync_ledger' => 'op_id',
    ];

    /**
     * Cleanups that must run before the fixtures they point at are removed —
     * rows an endpoint wrote for a fixture organization
     * (Tests\Support\IdentityHarness). A test file's own afterEach runs
     * after this trait's cleanup, too late for those.
     *
     * @var list<Closure>
     */
    private array $cleanupFirst = [];

    /**
     * A user belongs to one organization (users.org_id). A user made without
     * one is written at once into this test's holding organization, and
     * moves to the organization of the first membership made for it.
     */
    private ?string $userHome = null;

    /** @var array<string, true> users still in the holding organization */
    private array $unplacedUsers = [];

    protected function cleanupFirst(Closure $callback): void
    {
        $this->cleanupFirst[] = $callback;
    }

    protected function cleanupFixtures(): void
    {
        foreach ($this->cleanupFirst as $callback) {
            $callback();
        }
        $this->cleanupFirst = [];

        // Identity rows (docs/design-identity-permissions.md) written for a
        // fixture organization — sign-ins, passwords, proven pushes — go
        // before the memberships and devices they point at.
        $orgIds = $this->fixtureIds['organizations'] ?? [];
        if ($orgIds !== []) {
            $this->fx()->table('sync_ledger')->whereIn('org_id', $orgIds)->whereNotNull('credential_id')->delete();
            $this->fx()->table('device_audit_log')->whereIn('org_id', $orgIds)->whereNotNull('credential_id')->delete();
            $this->fx()->table('audit_log')->whereIn('org_id', $orgIds)->whereIn('entity', ['member_credentials', 'member_passwords'])->delete();
            foreach (['login_attempts', 'member_credentials', 'member_passwords'] as $table) {
                $this->fx()->table($table)->whereIn('org_id', $orgIds)->delete();
            }
            // A clinic's own forms (publish_form()), their audit and ledger rows.
            $this->fx()->table('sync_ledger')->whereIn('org_id', $orgIds)->whereIn('entity', ['specialty_templates', 'form_definitions'])->delete();
            $this->fx()->table('audit_log')->whereIn('org_id', $orgIds)->whereIn('entity', ['specialty_templates', 'form_definitions'])->delete();
        }

        foreach (self::CLEANUP_ORDER as $table) {
            $ids = $this->fixtureIds[$table] ?? [];

            if ($ids !== []) {
                if ($table === 'organizations') {
                    // The append-only admin history retains its organization FK.
                    // Remove clinical fixtures, but keep that bare organization.
                    $retained = $this->asOwner()->table('platform.admin_log')->whereIn('org_id', $ids)->pluck('org_id')->all();
                    $ids = array_values(array_diff($ids, $retained));
                }
                $column = self::CLEANUP_KEY_COLUMN[$table] ?? 'id';
                $this->fx()->table($table)->whereIn($column, $ids)->delete();
            }
            if ($table === 'form_definitions' && $orgIds !== []) {
                $clinicTemplates = $this->fx()->table('specialty_templates')->whereIn('org_id', $orgIds)->pluck('id')->all();
                $this->fx()->table('form_definitions')->whereIn('template_id', $clinicTemplates)->delete();
                $this->fx()->table('specialty_templates')->whereIn('id', $clinicTemplates)->delete();
            }
            // Users the code under test created for a fixture organization belong to it (users.org_id).
            if ($table === 'users' && $orgIds !== []) {
                $this->fx()->table('users')->whereIn('org_id', $orgIds)->delete();
            }
        }

        $this->fixtureIds = [];
        $this->userHome = null;
        $this->unplacedUsers = [];
    }

    private function track(string $table, string $id): string
    {
        $this->fixtureIds[$table][] = $id;

        return $id;
    }

    /**
     * Every row a POST /api/staff call (add_staff_member(jsonb)) wrote for
     * one membership — its links, its audit and ledger rows, and the user
     * when the call created it — tracked so afterEach removes them before
     * the fixtures they point at. Only ids that exist are tracked, so a
     * refused call adopts nothing.
     */
    protected function adoptAddedStaff(string $membershipId, ?string $createdUserId = null): void
    {
        foreach ($this->fx()->table('audit_log')->where('entity_id', $membershipId)->pluck('id') as $id) {
            $this->track('audit_log', $id);
        }

        foreach (['membership_locations', 'membership_practitioners'] as $table) {
            $linkIds = $this->fx()->table($table)->where('membership_id', $membershipId)->pluck('id')->all();
            foreach ($linkIds as $id) {
                $this->track($table, $id);
            }
            foreach ($this->fx()->table('sync_ledger')->whereIn('entity_id', $linkIds)->pluck('op_id') as $opId) {
                $this->track('sync_ledger', $opId);
            }
        }

        foreach ($this->fx()->table('sync_ledger')->where('entity_id', $membershipId)->pluck('op_id') as $opId) {
            $this->track('sync_ledger', $opId);
        }

        if ($this->fx()->table('memberships')->where('id', $membershipId)->exists()) {
            $this->track('memberships', $membershipId);
        }

        if ($createdUserId !== null && $this->fx()->table('users')->where('id', $createdUserId)->exists()) {
            $this->track('users', $createdUserId);
        }
    }

    /**
     * A bare DateTimeInterface passed to insert()/update() gets formatted
     * by Laravel's query grammar as a naive "Y-m-d H:i:s" string with no
     * offset — fine when the app's timezone (config('app.timezone'),
     * Africa/Cairo) happens to match Postgres's session timezone, wrong
     * whenever it doesn't (confirmed in CI: a fresh postgres:16 container
     * defaults to UTC, so an "expired 1 minute ago" fixture landed hours
     * in the future and the expiry test passed locally but failed in CI —
     * see api/docs/rls.md). Every make*() below that writes a
     * timestamptz column runs its attributes through this first.
     * `visit_date` (a plain date, not a timestamp) is deliberately exempt
     * — see makeVisit()'s own comment.
     *
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function normalizeTimestamps(array $attributes): array
    {
        foreach ($attributes as $key => $value) {
            if ($value instanceof \DateTimeInterface) {
                $attributes[$key] = $value->toIso8601String();
            }
        }

        return $attributes;
    }

    protected function makeOrganization(string $name = 'org', string $planTier = 'small'): string
    {
        $id = (string) Str::uuid();

        $this->fx()->table('organizations')->insert($this->normalizeTimestamps([
            'id' => $id,
            'name' => $name,
            'plan_tier' => $planTier,
            'created_at' => now(),
        ]));

        return $this->track('organizations', $id);
    }

    protected function makeLocation(string $orgId, string $name = 'loc', bool $isActive = true): string
    {
        $id = (string) Str::uuid();

        $this->fx()->table('locations')->insert([
            'id' => $id,
            'org_id' => $orgId,
            'name' => $name,
            'address' => 'addr',
            'phone' => '01'.random_int(100000000, 999999999),
            'is_active' => $isActive,
        ]);

        return $this->track('locations', $id);
    }

    /**
     * A user of $orgId; without $orgId, of this test's holding organization
     * until makeMembership() moves it to the membership's organization.
     */
    protected function makeUser(string $fullName = 'user', ?string $orgId = null): string
    {
        $id = (string) Str::uuid();
        if ($orgId === null) {
            $orgId = $this->userHome ??= $this->makeOrganization('fixture users');
            $this->unplacedUsers[$id] = true;
        }

        $this->fx()->table('users')->insert([
            'id' => $id,
            'org_id' => $orgId,
            'full_name' => $fullName,
            'phone' => '02'.Str::lower(Str::random(9)),
            'is_active' => true,
        ]);

        return $this->track('users', $id);
    }

    /**
     * Null $orgId mirrors real v1 usage (docs/schema.md: every practitioner
     * points at the single system-wide "general" row) — deliberately NOT
     * scoped to a fixture org, since that is the actual production shape.
     */
    protected function makeSpecialtyTemplate(?string $orgId, string $key = 'general'): string
    {
        $id = (string) Str::uuid();

        $this->fx()->table('specialty_templates')->insert([
            'id' => $id,
            'org_id' => $orgId,
            'key' => $key,
            'name' => 'General',
            'generation' => 'none',
            'pricing_mode' => 'per_item',
            'unit_label' => 'unit',
            'provider_label' => 'provider',
        ]);

        return $this->track('specialty_templates', $id);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    protected function makeFormDefinition(string $templateId, array $overrides = []): string
    {
        $id = (string) Str::uuid();

        $this->fx()->table('form_definitions')->insert(array_merge([
            'id' => $id,
            'template_id' => $templateId,
            'version' => 1,
            'schema' => json_encode(['fields' => []]),
            'is_current' => true,
        ], $overrides));

        return $this->track('form_definitions', $id);
    }

    protected function makePractitioner(string $orgId, string $specialtyId, string $fullName = 'practitioner'): string
    {
        $id = (string) Str::uuid();

        $this->fx()->table('practitioners')->insert([
            'id' => $id,
            'org_id' => $orgId,
            'user_id' => null,
            'full_name' => $fullName,
            'specialty_id' => $specialtyId,
            'title' => 'Dr.',
            'is_active' => true,
        ]);

        return $this->track('practitioners', $id);
    }

    /**
     * @param  array{role?:string,location_scope?:string,practitioner_scope?:string,practitioner_id?:?string,is_active?:bool}  $overrides
     */
    protected function makeMembership(string $userId, string $orgId, array $overrides = []): string
    {
        $id = (string) Str::uuid();
        if (isset($this->unplacedUsers[$userId])) {
            $this->fx()->table('users')->where('id', $userId)->update(['org_id' => $overrides['org_id'] ?? $orgId]);
            unset($this->unplacedUsers[$userId]);
        }

        $this->fx()->table('memberships')->insert(array_merge([
            'id' => $id,
            'user_id' => $userId,
            'org_id' => $orgId,
            'role' => 'assistant',
            'location_scope' => 'all',
            'practitioner_scope' => 'all',
            'practitioner_id' => null,
            'pin_hash' => 'test-hash',
            'pin_salt' => 'test-salt',
            'is_active' => true,
        ], $overrides));

        return $this->track('memberships', $id);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    protected function makeActivationCode(string $orgId, string $locationId, string $plainCode, array $overrides = []): string
    {
        $id = (string) Str::uuid();

        $attributes = $this->normalizeTimestamps(array_merge([
            'id' => $id,
            'org_id' => $orgId,
            'location_id' => $locationId,
            'code_hash' => hash('sha256', $plainCode),
            'expires_at' => now()->addHours(72),
            'used_at' => null,
            'used_by_device_id' => null,
            'created_at' => now(),
        ], $overrides));

        $this->fx()->table('activation_codes')->insert($attributes);

        return $this->track('activation_codes', $id);
    }

    /**
     * $series defaults to the next free series at $locationId (max + 1),
     * the same rule register_device(jsonb) applies
     * (2026_09_12_000025_assign_device_series_at_registration.php).
     */
    protected function makeDevice(string $orgId, string $locationId, string $membershipId, ?string $id = null, ?int $series = null): string
    {
        $id ??= (string) Str::uuid();
        $series ??= (int) $this->fx()->table('device')->where('location_id', $locationId)->max('series') + 1;

        $this->fx()->table('device')->insert($this->normalizeTimestamps([
            'id' => $id,
            'org_id' => $orgId,
            'location_id' => $locationId,
            'membership_id' => $membershipId,
            'registered_at' => now(),
            'series' => $series,
        ]));

        return $this->track('device', $id);
    }

    protected function makeMembershipLocation(string $membershipId, string $locationId): string
    {
        $id = (string) Str::uuid();

        $this->fx()->table('membership_locations')->insert([
            'id' => $id,
            'membership_id' => $membershipId,
            'location_id' => $locationId,
        ]);

        return $this->track('membership_locations', $id);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    protected function makeDayState(string $practitionerId, string $locationId, string $date, array $overrides = []): string
    {
        $id = (string) Str::uuid();

        $this->fx()->table('day_state')->insert(array_merge([
            'id' => $id,
            'practitioner_id' => $practitionerId,
            'location_id' => $locationId,
            'date' => $date,
            'delay_minutes' => 0,
            'is_closed' => false,
            'avg_consult_minutes' => null,
        ], $overrides));

        return $this->track('day_state', $id);
    }

    protected function makePatient(string $orgId, string $fullName = 'patient'): string
    {
        $id = (string) Str::uuid();

        $this->fx()->table('patients')->insert($this->normalizeTimestamps([
            'id' => $id,
            'org_id' => $orgId,
            'full_name' => $fullName,
            'created_at' => now(),
        ]));

        return $this->track('patients', $id);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    protected function makeVisit(string $orgId, string $locationId, string $practitionerId, string $patientId, string $createdBy, array $overrides = []): string
    {
        $id = (string) Str::uuid();

        $this->fx()->table('visits')->insert($this->normalizeTimestamps(array_merge([
            'id' => $id,
            'org_id' => $orgId,
            'location_id' => $locationId,
            'practitioner_id' => $practitionerId,
            'patient_id' => $patientId,
            // A plain date string already, not a DateTimeInterface — exempt
            // from normalizeTimestamps() by construction, and correctly so:
            // "today" here means the Cairo calendar date (docs/schema.md's
            // "day is a YYYY-MM-DD string in Africa/Cairo" convention), which
            // is exactly what the app-timezone-based now() already gives.
            'visit_date' => now()->toDateString(),
            'position' => 1,
            'status' => 'booked',
            'is_overbooked' => false,
            'source' => 'walkin',
            'created_by' => $createdBy,
            'created_at' => now(),
        ], $overrides)));

        return $this->track('visits', $id);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    protected function makeAuditLog(string $orgId, string $actorMembershipId, array $overrides = []): string
    {
        $id = (string) Str::uuid();

        $this->fx()->table('audit_log')->insert($this->normalizeTimestamps(array_merge([
            'id' => $id,
            'org_id' => $orgId,
            'actor_membership_id' => $actorMembershipId,
            'entity' => 'patients',
            'entity_id' => (string) Str::uuid(),
            'action' => 'create',
            'at' => now(),
            'seq' => random_int(1, PHP_INT_MAX),
        ], $overrides)));

        return $this->track('audit_log', $id);
    }

    /**
     * One device audit row, as a device pushed it (docs/audit-sync.md).
     *
     * @param  array<string, mixed>  $overrides
     */
    protected function makeDeviceAuditLog(string $orgId, string $actorMembershipId, string $deviceId, array $overrides = []): string
    {
        $attributes = $this->normalizeTimestamps(array_merge([
            'id' => (string) Str::uuid(),
            'org_id' => $orgId,
            'location_id' => null,
            'practitioner_id' => null,
            'actor_membership_id' => $actorMembershipId,
            'pushed_by_membership_id' => $actorMembershipId,
            'device_id' => $deviceId,
            'entity' => 'patients',
            'entity_id' => (string) Str::uuid(),
            'action' => 'create',
            'before' => null,
            'after' => json_encode(['full_name' => 'patient']),
            'at' => now(),
        ], $overrides));

        $this->fx()->table('device_audit_log')->insert($attributes);

        return $this->track('device_audit_log', $attributes['id']);
    }

    /**
     * A live person credential on a device (member_credentials). Removed by
     * cleanupFixtures with its organization's other identity rows.
     *
     * @param  array<string, mixed>  $publicKey  a P-256 public JWK
     */
    protected function makeMemberCredential(string $orgId, string $membershipId, string $deviceId, array $publicKey, ?string $id = null): string
    {
        $id ??= (string) Str::uuid();

        $this->fx()->table('member_credentials')->insert($this->normalizeTimestamps([
            'id' => $id,
            'org_id' => $orgId,
            'membership_id' => $membershipId,
            'device_id' => $deviceId,
            'public_key' => json_encode($publicKey),
            'created_at' => now(),
        ]));

        return $id;
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    protected function makeSyncLedgerRow(string $orgId, string $actorMembershipId, string $deviceId, array $overrides = []): string
    {
        $attributes = $this->normalizeTimestamps(array_merge([
            'op_id' => (string) Str::uuid(),
            'org_id' => $orgId,
            'entity' => 'patients',
            'entity_id' => (string) Str::uuid(),
            'rev' => 1,
            'actor_membership_id' => $actorMembershipId,
            'device_id' => $deviceId,
            'applied_at' => now(),
            'client_created_at' => now(),
        ], $overrides));

        $this->fx()->table('sync_ledger')->insert($attributes);

        // Tracked from the merged result, not a locally-generated value —
        // an $overrides['op_id'] must be the id cleanup actually deletes.
        return $this->track('sync_ledger', $attributes['op_id']);
    }

    /**
     * Every table in the public schema that carries an RLS policy — i.e.
     * every table except Laravel's own infrastructure tables. Shared by the
     * structural test and the no-membership test so both walk the same list.
     *
     * @return list<string>
     */
    protected function rlsTableNames(): array
    {
        $allowlist = self::laravelInfrastructureTables();

        $rows = $this->asApp()->select(<<<'SQL'
            SELECT c.relname
            FROM pg_class c
            JOIN pg_namespace n ON n.oid = c.relnamespace
            WHERE n.nspname = 'public' AND c.relkind = 'r'
            ORDER BY c.relname
        SQL);

        return collect($rows)
            ->pluck('relname')
            ->reject(fn (string $name) => in_array($name, $allowlist, true))
            ->values()
            ->all();
    }

    /**
     * @return list<string>
     */
    protected static function laravelInfrastructureTables(): array
    {
        return [
            'migrations', 'sessions', 'cache', 'cache_locks', 'jobs',
            'job_batches', 'failed_jobs', 'personal_access_tokens', 'proof_nonces',
        ];
    }
}

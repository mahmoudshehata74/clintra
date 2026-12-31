<?php

namespace Tests\Support;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;

/**
 * Rows of any table with row level security, for two organizations, for the
 * policy matrix (tests/Feature/Rls/RlsPolicyMatrixTest.php).
 *
 * insert($table, $org) writes a valid row of $org through clintra_fixtures,
 * creating every NOT NULL parent in the same organization first (one per
 * table and organization, except where a unique key needs a fresh one);
 * attributes() builds the same row without writing it. $overrides replace
 * columns, which is how a row of A gets a parent of B. Every row written is
 * removed by cleanup(), newest first.
 *
 * attempt() runs one statement as clintra_app under a membership in its own
 * transaction and always rolls it back: the outcome is the affected row
 * count, or the SQLSTATE of the refusal.
 */
final class TenantMatrix
{
    /**
     * Every public table with row level security and its foreign keys (one row per key, or one null row):
     * single-column keys, and keys (column, org_id) -> parent (id, org_id), which bind the parent to the
     * row's own organization (`bound`).
     */
    public const CATALOG_SQL = <<<'SQL'
        SELECT c.relname AS tbl, a.attname AS col, p.relname AS parent, a.attnotnull AS notnull,
            cardinality(k.conkey) = 2 AS bound
        FROM pg_class c
        JOIN pg_namespace n ON n.oid = c.relnamespace AND n.nspname = 'public'
        LEFT JOIN pg_constraint k ON k.conrelid = c.oid AND k.contype = 'f' AND (cardinality(k.conkey) = 1
            OR (cardinality(k.conkey) = 2
                -- Bound to the organization, or to a branch of it (payments to their invoice's).
                AND (SELECT o.attname FROM pg_attribute o WHERE o.attrelid = c.oid AND o.attnum = k.conkey[2]) IN ('org_id', 'location_id')
                AND (SELECT o.attname FROM pg_attribute o WHERE o.attrelid = k.confrelid AND o.attnum = k.confkey[2])
                    = (SELECT o.attname FROM pg_attribute o WHERE o.attrelid = c.oid AND o.attnum = k.conkey[2])))
        LEFT JOIN pg_attribute a ON a.attrelid = c.oid AND a.attnum = k.conkey[1]
        LEFT JOIN pg_class p ON p.oid = k.confrelid
        WHERE c.relkind = 'r' AND c.relrowsecurity
        ORDER BY c.relname, a.attname
    SQL;

    /** Tables whose primary key is not `id`. */
    private const KEY = ['sync_ledger' => 'op_id', 'sync_ops' => 'op_id', 'member_passwords' => 'membership_id', 'attachment_files' => 'attachment_id',
        'clinic_review_settings' => 'org_id', 'clinic_message_settings' => 'org_id', 'device_syncs' => 'device_id'];

    /** Foreign keys that must name a new parent every time (a unique key on them). */
    private const FRESH = [
        'memberships.user_id', 'member_passwords.membership_id', 'prescriptions.visit_id',
        'visit_form_data.visit_id', 'visit_form_revisions.visit_form_data_id', 'member_credentials.device_id',
        'follow_ups.visit_id', 'patient_clinical_profiles.patient_id', 'attachment_files.attachment_id',
        'turn_settings.location_id', 'device_syncs.device_id',
    ];

    /** Nullable foreign keys a valid row must still fill (a closed follow-up names who closed it). */
    private const FILLED = ['follow_ups.closed_by', 'attachments.removed_by', 'patient_clinical_profiles.review_consent_by'];

    /**
     * Tables whose key clintra_app may not assign (an identity column, or a
     * column outside its UPDATE grant): an update touches this column
     * instead, so the probe reaches the row level security policy.
     */
    private const TOUCH = ['login_attempts' => 'username', 'memberships' => 'display_name', 'practitioners' => 'full_name'];

    /** @var array<string, array<string, array{0: string, 1: bool}>> */
    private array $fks;

    /** @var array<string, string> "table:org" => key of the shared parent */
    private array $parents = [];

    /** @var list<array{0: string, 1: string, 2: mixed}> [table, key column, key] in insertion order */
    private array $written = [];

    /** Next message template key per organization ((org_id, key) is unique). */
    private int $templateKeys = 0;

    /** @var array<string, string> org => its base membership (the owner the matrix acts as, for A) */
    private array $owners = [];

    public function __construct(private readonly Connection $fx, array $fks)
    {
        $this->fks = $fks;
    }

    public static function keyOf(string $table): string
    {
        return self::KEY[$table] ?? 'id';
    }

    /** The column an update sets to itself to touch a row. */
    public static function touchOf(string $table): string
    {
        return self::TOUCH[$table] ?? self::keyOf($table);
    }

    /** A bare organization with a location and an owner of scope all/all. */
    public function organization(string $name): string
    {
        $org = (string) Str::uuid();
        $this->write('organizations', ['id' => $org, 'name' => $name, 'plan_tier' => 'small', 'created_at' => now()->toIso8601String()]);
        $this->parents['organizations:'.$org] = $org;
        $user = $this->write('users', $this->base('users', $org));
        $this->parents['users:'.$org] = $user;
        $this->owners[$org] = $this->write('memberships', [...$this->base('memberships', $org),
            'user_id' => $user, 'org_id' => $org, 'role' => 'owner']);
        $this->parents['memberships:'.$org] = $this->owners[$org];

        return $org;
    }

    public function owner(string $org): string
    {
        return $this->owners[$org];
    }

    /** The shared parent row of $table in $org, written on first use. */
    public function parent(string $table, string $org): mixed
    {
        return $this->parents[$table.':'.$org] ??= $this->insert($table, $org);
    }

    /** @param  array<string, mixed>  $overrides */
    public function insert(string $table, string $org, array $overrides = []): mixed
    {
        if ($table === 'users') {
            // A user of an organization (users.org_id), with a membership there.
            $user = $this->write('users', [...$this->base('users', $org), ...$overrides]);
            $this->write('memberships', [...$this->base('memberships', $org), 'user_id' => $user, 'org_id' => $org]);

            return $user;
        }

        return $this->write($table, $this->attributes($table, $org, $overrides));
    }

    /**
     * A valid row of $table for $org, parents written as needed, not itself written.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public function attributes(string $table, string $org, array $overrides = []): array
    {
        if ($table === 'visit_form_revisions') {
            return $this->revision($org, $overrides);
        }

        $row = $this->base($table, $org);
        foreach ($this->fks[$table] ?? [] as $column => [$parentTable, $notNull]) {
            if (array_key_exists($column, $overrides) || array_key_exists($column, $row)) {
                continue;
            }
            if (! $notNull && $parentTable !== 'organizations' && ! in_array($table.'.'.$column, self::FILLED, true)) {
                continue;
            }
            $row[$column] = match (true) {
                in_array($table.'.'.$column, self::FRESH, true) && $parentTable === 'users' => $this->write('users', $this->base('users', $org)),
                in_array($table.'.'.$column, self::FRESH, true) => $this->insert($parentTable, $org),
                default => $this->parent($parentTable, $org),
            };
        }

        return [...$row, ...$overrides];
    }

    /**
     * One statement as clintra_app with app.membership_id = $membership, rolled back.
     *
     * @return int|string the affected (or selected) row count, or the refusal's SQLSTATE
     */
    public static function attempt(Connection $app, string $membership, Closure $statement): int|string
    {
        $app->beginTransaction();
        try {
            $app->select("select set_config('app.membership_id', ?, true)", [$membership]);

            return (int) $statement($app);
        } catch (QueryException $e) {
            return (string) $e->getCode();
        } finally {
            $app->rollBack();
        }
    }

    /** Writes a row through clintra_fixtures; null when the database refuses it (the shape cannot exist). */
    public function tryInsert(string $table, array $attributes): mixed
    {
        try {
            return $this->fx->transaction(fn () => $this->write($table, $attributes));
        } catch (QueryException) {
            return null;
        }
    }

    public function cleanup(): void
    {
        foreach (array_reverse($this->written) as [$table, $column, $key]) {
            $this->fx->table($table)->where($column, $key)->delete();
        }
        $this->written = [];
    }

    private function write(string $table, array $attributes): mixed
    {
        $column = self::keyOf($table);
        if ($table === 'login_attempts') {
            $key = $this->fx->table($table)->insertGetId($attributes);
        } else {
            $this->fx->table($table)->insert($attributes);
            $key = $attributes[$column];
        }
        $this->written[] = [$table, $column, $key];

        return $key;
    }

    /** A completed visit with an empty form, and a first revision of that form. */
    private function revision(string $org, array $overrides): array
    {
        $visit = $this->insert('visits', $org, ['status' => 'completed']);
        $form = $this->insert('visit_form_data', $org, ['visit_id' => $visit]);

        return [
            'id' => (string) Str::uuid(), 'org_id' => $org, 'visit_id' => $visit, 'visit_form_data_id' => $form,
            'revision_no' => 1, 'replaced_rev' => 1, 'previous_data' => '{}', 'new_data' => '{"complaint":"x"}',
            'reason' => 'matrix', 'corrected_by' => $this->owners[$org], 'corrected_at' => now()->toIso8601String(),
            'device_id' => $this->parent('device', $org), ...$overrides,
        ];
    }

    /** Every non-foreign-key NOT NULL column of $table, valid and unique. */
    private function base(string $table, string $org): array
    {
        $id = (string) Str::uuid();
        $now = now()->toIso8601String();
        $n = random_int(1, 2_000_000_000);
        $small = random_int(1, 32000);
        $date = now()->subDays(random_int(0, 3000))->toDateString();

        return match ($table) {
            'organizations' => ['id' => $id, 'name' => 'matrix-org', 'plan_tier' => 'small', 'created_at' => $now],
            'users' => ['id' => $id, 'org_id' => $org, 'full_name' => 'matrix user', 'phone' => '+20'.random_int(1000000000, 1999999999), 'is_active' => true],
            'memberships' => ['id' => $id, 'role' => 'assistant', 'location_scope' => 'all', 'practitioner_scope' => 'all',
                'pin_hash' => str_repeat('ab', 32), 'pin_salt' => str_repeat('cd', 16), 'is_active' => true],
            'locations' => ['id' => $id, 'name' => 'matrix branch', 'address' => 'addr', 'phone' => '01'.random_int(100000000, 999999999), 'is_active' => true],
            'specialty_templates' => ['id' => $id, 'key' => 'matrix-'.Str::random(8), 'name' => 'matrix', 'generation' => 'none',
                'pricing_mode' => 'per_item', 'unit_label' => 'unit', 'provider_label' => 'provider'],
            'form_definitions' => ['id' => $id, 'version' => 1, 'schema' => '{"fields":[]}', 'is_current' => false],
            'practitioners' => ['id' => $id, 'full_name' => 'matrix doctor', 'title' => 'Dr.', 'is_active' => true],
            'patients' => ['id' => $id, 'full_name' => 'matrix patient', 'created_at' => $now],
            'services' => ['id' => $id, 'name' => 'matrix service', 'duration_minutes' => 15, 'default_price' => 100, 'is_active' => true],
            'service_price_overrides' => ['id' => $id, 'price' => 100],
            'practitioner_locations' => ['id' => $id, 'is_active' => true],
            'membership_locations', 'membership_practitioners' => ['id' => $id],
            'device' => ['id' => $id, 'registered_at' => $now, 'series' => $small],
            'activation_codes' => ['id' => $id, 'code_hash' => hash('sha256', $id), 'expires_at' => now()->addDay()->toIso8601String(), 'created_at' => $now],
            'admin_code_notices' => ['id' => $id, 'purpose' => 'device'],
            'audit_log' => ['id' => $id, 'entity' => 'patients', 'entity_id' => (string) Str::uuid(), 'action' => 'create', 'at' => $now, 'seq' => $n],
            'device_audit_log' => ['id' => $id, 'entity' => 'patients', 'entity_id' => (string) Str::uuid(), 'action' => 'create', 'at' => $now],
            'sync_ledger' => ['op_id' => $id, 'entity' => 'patients', 'entity_id' => (string) Str::uuid(), 'rev' => 1, 'applied_at' => $now, 'client_created_at' => $now],
            'sync_ops' => ['op_id' => $id, 'entity' => 'patients', 'entity_id' => (string) Str::uuid(), 'action' => 'create', 'payload' => '{}', 'created_at' => $now],
            'sync_review' => ['id' => $id, 'entity' => 'patients', 'entity_id' => (string) Str::uuid(), 'reason' => 'matrix', 'payload' => '{}', 'needs_review' => true, 'created_at' => $now],
            'member_credentials' => ['id' => $id, 'public_key' => '{"kty":"EC"}', 'created_at' => $now],
            'member_passwords' => ['password_hash' => 'matrix', 'set_at' => $now],
            'login_attempts' => ['username' => 'matrix'],
            'invoices' => ['id' => $id, 'number' => $n, 'issued_year' => 2026, 'total' => 100, 'paid' => 0, 'status' => 'unpaid', 'issued_at' => $now, 'series' => $small],
            'invoice_items' => ['id' => $id, 'description' => 'matrix', 'qty' => 1, 'unit_price' => 100, 'total' => 100],
            'payments' => ['id' => $id, 'amount' => 100, 'method' => 'cash', 'receipt_number' => (string) $n, 'after_close' => false, 'created_at' => $now, 'series' => $small],
            'cash_close' => ['id' => $id, 'date' => $date, 'total_expected' => 0, 'total_collected' => 0, 'difference' => 0, 'closed_at' => $now, 'opening_amount' => 0],
            'day_state' => ['id' => $id, 'date' => $date, 'delay_minutes' => 0, 'is_closed' => false],
            'schedules' => ['id' => $id, 'weekday' => 1, 'start_time' => '09:00', 'end_time' => '12:00', 'mode' => 'queue'],
            'schedule_exceptions' => ['id' => $id, 'date' => $date, 'type' => 'closed'],
            'visits' => ['id' => $id, 'visit_date' => $date, 'position' => $n, 'status' => 'booked', 'is_overbooked' => false, 'source' => 'walkin', 'created_at' => $now],
            'visit_form_data' => ['id' => $id, 'data' => '{}'],
            'care_plans' => ['id' => $id, 'goal' => 'g', 'diagnosis' => 'd', 'planned_count' => 1, 'total_price' => 100, 'paid' => 0,
                'status' => 'active', 'started_at' => $now, 'expected_end' => $now],
            'care_plan_items' => ['id' => $id, 'sequence' => 1, 'min_gap_days' => 0, 'price' => 100, 'status' => 'planned'],
            'prescriptions' => ['id' => $id, 'series' => $small, 'issued_year' => 2026, 'number' => $n, 'created_at' => $now],
            'prescription_items' => ['id' => $id, 'name' => 'matrix', 'instructions' => 'once', 'position' => 1],
            // An active name is one per practitioner: each base row names its own.
            // With its consent recorded, so review_consent_by (a key the matrix points at either clinic) passes the set-together CHECK.
            'patient_clinical_profiles' => ['id' => $id, 'updated_at' => $now, 'review_consent' => 'yes', 'review_consent_at' => $now],
            'attachments' => ['id' => $id, 'kind' => 'photo', 'title' => 'matrix', 'taken_on' => '2026-12-20', 'mime' => 'image/jpeg',
                // Removed, so removed_by (a key the matrix points at either clinic) is allowed by the both-or-neither CHECK.
                'size_bytes' => 1, 'sha256' => str_repeat('a', 64), 'created_at' => $now, 'removed_at' => $now],
            'attachment_files' => ['content' => 'matrix'],
            'clinic_review_settings' => ['mode' => 'off'],
            'clinic_message_settings' => ['enabled' => false],
            'auto_messages' => ['id' => $id, 'template_key' => 'booking_confirmation', 'visit_at' => $now, 'booked_at' => $now, 'status' => 'queued',
                'created_at' => $now, 'updated_at' => $now],
            // Done, so it holds no input (the ended-review CHECK).
            'visit_reviews' => ['id' => $id, 'mode' => 'visible', 'status' => 'done', 'input_hash' => str_repeat('a', 64), 'provider' => 'fake',
                'prompt_version' => 'v1', 'created_at' => $now],
            'visit_review_marks' => ['id' => $id, 'mark' => 'useful', 'marked_at' => $now],
            'visit_links' => ['id' => $id, 'token_hash' => hash('sha256', $id), 'expires_at' => $now, 'created_at' => $now],
            'turn_settings' => ['id' => $id, 'enabled' => true, 'near_at' => 3, 'updated_at' => $now],
            'device_syncs' => ['synced_at' => $now],
            'visit_responses' => ['id' => $id, 'response' => 'coming', 'created_at' => $now],
            'prescription_templates' => ['id' => $id, 'name' => "matrix {$n}", 'items' => '[{"name": "x", "instructions": "y", "is_ongoing": false}]',
                'created_at' => $now],
            'message_templates' => ['id' => $id, 'key' => ['booking_confirmation', 'appointment_reminder', 'post_visit_followup',
                'care_plan_session_reminder', 'balance_reminder'][$this->templateKeys++ % 5], 'body' => 'b', 'updated_at' => $now],
            // Closed, so every key, closed_by included, can be pointed at another organization.
            'follow_ups' => ['id' => $id, 'due_date' => $date, 'status' => 'closed', 'closed_reason' => 'refused',
                'closed_at' => $now, 'created_at' => $now],
            'messages' => ['id' => $id, 'template_key' => 'custom', 'channel' => 'sms', 'phone' => '+201000000000', 'body' => 'b', 'attempted_at' => $now, 'created_at' => $now],
            default => throw new \LogicException("TenantMatrix: no base row for {$table}"),
        };
    }
}

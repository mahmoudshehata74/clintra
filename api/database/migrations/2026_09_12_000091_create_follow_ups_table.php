<?php

use App\Support\Migrations\EnablesRowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * follow_ups (docs/design-phase-2-4.md, P1; docs/schema.md's v32
 * additions): the follow-up a visit's practitioner asked for, one row per
 * visit, never deleted. A table of its own rather than a visit column: a
 * visit on a closed day must not change later, while a follow-up's due date
 * and state do. No free text: a due date, open or closed, and why it was
 * closed.
 *
 * Built as every synced table now is (api/docs/rls.md's "How to add a new
 * table" and "Tenant scope"): a client-made uuid, every reference bound to
 * the row's organization by a composite key, rev with enforce_row_rev(),
 * FORCE RLS with the visits scope for USING and WITH CHECK, and clintra_app
 * holding only the writes devices make — INSERT, and UPDATE of the five
 * columns a follow-up changes; no DELETE (the sync applier refuses one as
 * follow_up_immutable before it reaches the grant).
 *
 * The message template key `followup_due` ("متابعة متأخرة") joins both CHECK
 * constraints of 2026_09_12_000029_create_messages_tables.php.
 */
return new class extends Migration
{
    use EnablesRowLevelSecurity;

    /** The visits policy expression (2026_09_11_170029_enable_rls_policies.php), without its care plan term. */
    private const SCOPE = 'org_id = current_org() AND location_id IN (SELECT * FROM allowed_locations())'
        .' AND practitioner_id IN (SELECT * FROM allowed_practitioners())';

    /** The columns a device changes on a follow-up (SyncedFixedColumnsTest reads this list). */
    public const WRITABLE = ['due_date', 'status', 'closed_reason', 'closed_by', 'closed_at'];

    private const TEMPLATE_KEYS = [
        'booking_confirmation', 'appointment_reminder', 'post_visit_followup',
        'care_plan_session_reminder', 'balance_reminder', 'custom',
    ];

    private const EDITABLE_TEMPLATE_KEYS = [
        'booking_confirmation', 'appointment_reminder', 'post_visit_followup',
        'care_plan_session_reminder', 'balance_reminder',
    ];

    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE follow_ups (
                id uuid PRIMARY KEY,
                org_id uuid NOT NULL REFERENCES organizations (id) ON DELETE RESTRICT,
                location_id uuid NOT NULL,
                patient_id uuid NOT NULL,
                practitioner_id uuid NOT NULL,
                visit_id uuid NOT NULL,
                due_date date NOT NULL,
                status text NOT NULL,
                closed_reason text NULL,
                closed_by uuid NULL,
                closed_at timestamptz NULL,
                created_by uuid NOT NULL,
                created_at timestamptz NOT NULL,
                rev integer NOT NULL DEFAULT 1,
                CONSTRAINT follow_ups_visit_id_unique UNIQUE (visit_id),
                CONSTRAINT follow_ups_location_id_foreign FOREIGN KEY (location_id, org_id)
                    REFERENCES locations (id, org_id) ON DELETE RESTRICT,
                CONSTRAINT follow_ups_patient_id_foreign FOREIGN KEY (patient_id, org_id)
                    REFERENCES patients (id, org_id) ON DELETE RESTRICT,
                CONSTRAINT follow_ups_practitioner_id_foreign FOREIGN KEY (practitioner_id, org_id)
                    REFERENCES practitioners (id, org_id) ON DELETE RESTRICT,
                CONSTRAINT follow_ups_visit_id_foreign FOREIGN KEY (visit_id, org_id)
                    REFERENCES visits (id, org_id) ON DELETE RESTRICT,
                CONSTRAINT follow_ups_closed_by_foreign FOREIGN KEY (closed_by, org_id)
                    REFERENCES memberships (id, org_id) ON DELETE RESTRICT,
                CONSTRAINT follow_ups_created_by_foreign FOREIGN KEY (created_by, org_id)
                    REFERENCES memberships (id, org_id) ON DELETE RESTRICT,
                CONSTRAINT follow_ups_status_check CHECK (status IN ('open', 'closed')),
                CONSTRAINT follow_ups_closed_reason_check
                    CHECK (closed_reason IS NULL OR closed_reason IN ('not_needed', 'refused', 'unreachable')),
                -- Open: no reason, no closer, no time. Closed: all three.
                CONSTRAINT follow_ups_closed_check CHECK (
                    (status = 'open' AND closed_reason IS NULL AND closed_by IS NULL AND closed_at IS NULL)
                    OR (status = 'closed' AND closed_reason IS NOT NULL AND closed_by IS NOT NULL AND closed_at IS NOT NULL)
                )
            );
            CREATE INDEX follow_ups_org_id_index ON follow_ups (org_id);
            CREATE INDEX follow_ups_location_id_index ON follow_ups (location_id);
            CREATE INDEX follow_ups_patient_id_index ON follow_ups (patient_id);
            CREATE INDEX follow_ups_practitioner_id_index ON follow_ups (practitioner_id);
            CREATE INDEX follow_ups_closed_by_index ON follow_ups (closed_by);
            CREATE INDEX follow_ups_created_by_index ON follow_ups (created_by);
            CREATE INDEX follow_ups_due_date_index ON follow_ups (due_date);
            CREATE TRIGGER follow_ups_enforce_rev BEFORE INSERT OR UPDATE ON follow_ups
                FOR EACH ROW EXECUTE FUNCTION enforce_row_rev();
            SQL);

        $this->enableRowLevelSecurity('follow_ups');
        DB::statement('CREATE POLICY follow_ups_scope ON follow_ups USING ('.self::SCOPE.') WITH CHECK ('.self::SCOPE.')');
        // clintra_app holds only the writes the sync applier makes.
        DB::statement('REVOKE UPDATE, DELETE ON follow_ups FROM clintra_app');
        DB::statement('GRANT UPDATE ('.implode(', ', self::WRITABLE).') ON follow_ups TO clintra_app');

        $this->templateKeys([...self::TEMPLATE_KEYS, 'followup_due'], [...self::EDITABLE_TEMPLATE_KEYS, 'followup_due']);
    }

    public function down(): void
    {
        // Rows written under the new key would fail the old constraints:
        // down() refuses (the CHECK below raises) rather than deleting them.
        $this->templateKeys(self::TEMPLATE_KEYS, self::EDITABLE_TEMPLATE_KEYS);
        DB::statement('DROP TABLE follow_ups');
    }

    /**
     * @param  list<string>  $keys
     * @param  list<string>  $editable
     */
    private function templateKeys(array $keys, array $editable): void
    {
        DB::statement('ALTER TABLE messages DROP CONSTRAINT messages_template_key_check');
        DB::statement('ALTER TABLE messages ADD CONSTRAINT messages_template_key_check CHECK (template_key IN ('.$this->quoted($keys).'))');
        DB::statement('ALTER TABLE message_templates DROP CONSTRAINT message_templates_key_check');
        DB::statement('ALTER TABLE message_templates ADD CONSTRAINT message_templates_key_check CHECK (key IN ('.$this->quoted($editable).'))');
    }

    /** @param  list<string>  $values */
    private function quoted(array $values): string
    {
        return implode(', ', array_map(fn (string $value) => "'{$value}'", $values));
    }
};

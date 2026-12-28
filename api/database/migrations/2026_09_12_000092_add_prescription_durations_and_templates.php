<?php

use App\Support\Migrations\EnablesRowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Prescriptions, phase 2 (docs/design-phase-2-4.md, P3; docs/schema.md's v33
 * additions):
 *
 * - prescription_items gains a number beside its duration text:
 *   `duration_days` (1 to 730, or null when the text says no number) and
 *   `is_ongoing` ("مستمر"; then no number). What prints stays the text. A
 *   device changes both, so clintra_app's UPDATE grant (000088) gains them.
 * - prescription_templates ("روشتات محفوظة"): a practitioner's saved lists,
 *   synced, never deleted (archived instead), the items as JSON the sync
 *   applier validates. One active name per practitioner. Built as every
 *   synced table now is (api/docs/rls.md's "How to add a new table"): a
 *   client-made uuid, every reference bound to the organization by a
 *   composite key, rev with enforce_row_rev(), FORCE RLS for USING and WITH
 *   CHECK on the organization and the practitioners the caller may see (a
 *   template has no branch), INSERT and UPDATE of the three columns a device
 *   changes, no DELETE.
 */
return new class extends Migration
{
    use EnablesRowLevelSecurity;

    private const SCOPE = 'org_id = current_org() AND practitioner_id IN (SELECT * FROM allowed_practitioners())';

    /** The columns a device changes on a saved list (SyncedFixedColumnsTest reads this list). */
    public const WRITABLE = ['name', 'items', 'archived_at'];

    /** prescription_items' new columns, added to its UPDATE grant (SyncedFixedColumnsTest reads this list). */
    public const ITEM_WRITABLE = ['duration_days', 'is_ongoing'];

    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE prescription_items
                ADD COLUMN duration_days smallint NULL,
                ADD COLUMN is_ongoing boolean NOT NULL DEFAULT false,
                ADD CONSTRAINT prescription_items_duration_days_check
                    CHECK (duration_days IS NULL OR duration_days BETWEEN 1 AND 730),
                -- "مستمر" has no end, so no number of days.
                ADD CONSTRAINT prescription_items_ongoing_check CHECK (NOT is_ongoing OR duration_days IS NULL);

            CREATE TABLE prescription_templates (
                id uuid PRIMARY KEY,
                org_id uuid NOT NULL REFERENCES organizations (id) ON DELETE RESTRICT,
                practitioner_id uuid NOT NULL,
                name text NOT NULL,
                items jsonb NOT NULL,
                archived_at timestamptz NULL,
                created_by uuid NOT NULL,
                created_at timestamptz NOT NULL,
                rev integer NOT NULL DEFAULT 1,
                CONSTRAINT prescription_templates_practitioner_id_foreign FOREIGN KEY (practitioner_id, org_id)
                    REFERENCES practitioners (id, org_id) ON DELETE RESTRICT,
                CONSTRAINT prescription_templates_created_by_foreign FOREIGN KEY (created_by, org_id)
                    REFERENCES memberships (id, org_id) ON DELETE RESTRICT,
                CONSTRAINT prescription_templates_name_check CHECK (btrim(name) <> '' AND char_length(name) <= 80),
                CONSTRAINT prescription_templates_items_check
                    CHECK (jsonb_typeof(items) = 'array' AND jsonb_array_length(items) BETWEEN 1 AND 20)
            );
            CREATE INDEX prescription_templates_org_id_index ON prescription_templates (org_id);
            CREATE INDEX prescription_templates_practitioner_id_index ON prescription_templates (practitioner_id);
            CREATE INDEX prescription_templates_created_by_index ON prescription_templates (created_by);
            -- One active list per name for a practitioner; archived ones keep theirs.
            CREATE UNIQUE INDEX prescription_templates_active_name_unique
                ON prescription_templates (practitioner_id, lower(btrim(name))) WHERE archived_at IS NULL;
            CREATE TRIGGER prescription_templates_enforce_rev BEFORE INSERT OR UPDATE ON prescription_templates
                FOR EACH ROW EXECUTE FUNCTION enforce_row_rev();
            SQL);

        $this->enableRowLevelSecurity('prescription_templates');
        DB::statement('CREATE POLICY prescription_templates_scope ON prescription_templates USING ('.self::SCOPE.') WITH CHECK ('.self::SCOPE.')');
        // clintra_app holds only the writes the sync applier makes.
        DB::statement('REVOKE UPDATE, DELETE ON prescription_templates FROM clintra_app');
        DB::statement('GRANT UPDATE ('.implode(', ', self::WRITABLE).') ON prescription_templates TO clintra_app');
        DB::statement('GRANT UPDATE ('.implode(', ', self::ITEM_WRITABLE).') ON prescription_items TO clintra_app');
    }

    public function down(): void
    {
        DB::statement('DROP TABLE prescription_templates');
        // Dropping the columns drops their constraints and their column grants.
        DB::statement('ALTER TABLE prescription_items DROP COLUMN is_ongoing, DROP COLUMN duration_days');
    }
};

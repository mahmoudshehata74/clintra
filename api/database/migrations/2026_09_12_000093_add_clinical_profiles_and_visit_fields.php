<?php

use App\Support\Migrations\EnablesRowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The clinical profile and three visit fields (docs/design-phase-2-4.md, P5;
 * docs/schema.md's v34 additions):
 *
 * - patient_clinical_profiles: one per patient, clinical — allergies (or
 *   "مفيش حساسية معروفة", never both), chronic conditions and current
 *   medications, as JSON lists the sync applier validates. Built as every
 *   synced table now is (api/docs/rls.md's "How to add a new table"): a
 *   client-made uuid, keys bound to the organization, rev with
 *   enforce_row_rev(), FORCE RLS on the organization for USING and WITH
 *   CHECK (a patient has no branch), INSERT and UPDATE of the columns a
 *   device changes, no DELETE.
 * - The general form's current definition gains optional keys `exam`,
 *   `investigations` and `pregnancy`, on the same definition (as
 *   2026_09_12_000069 added the vitals): old rows read them as empty.
 */
return new class extends Migration
{
    use EnablesRowLevelSecurity;

    /** The columns a device changes on a profile (SyncedFixedColumnsTest reads this list). */
    public const WRITABLE = ['allergies', 'no_known_allergies', 'chronic_conditions', 'current_medications', 'updated_by', 'updated_at'];

    private const FIELDS_BEFORE = [
        ['key' => 'systolic', 'label' => 'الضغط الانقباضي'],
        ['key' => 'diastolic', 'label' => 'الضغط الانبساطي'],
        ['key' => 'pulse', 'label' => 'النبض'],
        ['key' => 'temperature', 'label' => 'الحرارة'],
        ['key' => 'weight', 'label' => 'الوزن'],
        ['key' => 'height', 'label' => 'الطول'],
        ['key' => 'complaint', 'label' => 'الشكوى الرئيسية'],
        ['key' => 'diagnosis', 'label' => 'التشخيص'],
    ];

    /** The general form after this migration: contract/reference-data.json holds the same. */
    private const FIELDS_AFTER = [
        ['key' => 'systolic', 'label' => 'الضغط الانقباضي'],
        ['key' => 'diastolic', 'label' => 'الضغط الانبساطي'],
        ['key' => 'pulse', 'label' => 'النبض'],
        ['key' => 'temperature', 'label' => 'الحرارة'],
        ['key' => 'weight', 'label' => 'الوزن'],
        ['key' => 'height', 'label' => 'الطول'],
        ['key' => 'complaint', 'label' => 'الشكوى الرئيسية'],
        ['key' => 'exam', 'label' => 'الفحص'],
        ['key' => 'investigations', 'label' => 'نتايج تحاليل وأشعة'],
        ['key' => 'pregnancy', 'label' => 'حمل'],
        ['key' => 'diagnosis', 'label' => 'التشخيص'],
    ];

    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE patient_clinical_profiles (
                id uuid PRIMARY KEY,
                org_id uuid NOT NULL REFERENCES organizations (id) ON DELETE RESTRICT,
                patient_id uuid NOT NULL,
                allergies jsonb NOT NULL DEFAULT '[]'::jsonb,
                no_known_allergies boolean NOT NULL DEFAULT false,
                chronic_conditions jsonb NOT NULL DEFAULT '[]'::jsonb,
                current_medications jsonb NOT NULL DEFAULT '[]'::jsonb,
                updated_by uuid NOT NULL,
                updated_at timestamptz NOT NULL,
                rev integer NOT NULL DEFAULT 1,
                -- One per patient, held within the organization: another clinic cannot learn by a refused insert
                -- whether a patient id it does not own has a profile.
                CONSTRAINT patient_clinical_profiles_patient_id_unique UNIQUE (patient_id, org_id),
                CONSTRAINT patient_clinical_profiles_patient_id_foreign FOREIGN KEY (patient_id, org_id)
                    REFERENCES patients (id, org_id) ON DELETE RESTRICT,
                CONSTRAINT patient_clinical_profiles_updated_by_foreign FOREIGN KEY (updated_by, org_id)
                    REFERENCES memberships (id, org_id) ON DELETE RESTRICT,
                CONSTRAINT patient_clinical_profiles_lists_check CHECK (
                    jsonb_typeof(allergies) = 'array' AND jsonb_array_length(allergies) <= 20
                    AND jsonb_typeof(chronic_conditions) = 'array' AND jsonb_array_length(chronic_conditions) <= 20
                    AND jsonb_typeof(current_medications) = 'array' AND jsonb_array_length(current_medications) <= 30
                ),
                -- "مفيش حساسية معروفة" and a recorded allergy exclude each other.
                CONSTRAINT patient_clinical_profiles_allergies_check
                    CHECK (NOT no_known_allergies OR jsonb_array_length(allergies) = 0)
            );
            CREATE INDEX patient_clinical_profiles_org_id_index ON patient_clinical_profiles (org_id);
            CREATE INDEX patient_clinical_profiles_updated_by_index ON patient_clinical_profiles (updated_by);
            CREATE TRIGGER patient_clinical_profiles_enforce_rev BEFORE INSERT OR UPDATE ON patient_clinical_profiles
                FOR EACH ROW EXECUTE FUNCTION enforce_row_rev();
            SQL);

        $this->enableRowLevelSecurity('patient_clinical_profiles');
        DB::statement("CREATE POLICY patient_clinical_profiles_scope ON patient_clinical_profiles USING (org_id = current_org()) WITH CHECK (org_id = current_org())");
        // clintra_app holds only the writes the sync applier makes.
        DB::statement('REVOKE UPDATE, DELETE ON patient_clinical_profiles FROM clintra_app');
        DB::statement('GRANT UPDATE ('.implode(', ', self::WRITABLE).') ON patient_clinical_profiles TO clintra_app');

        $this->generalSchema(self::FIELDS_AFTER);
    }

    public function down(): void
    {
        $this->generalSchema(self::FIELDS_BEFORE);
        DB::statement('DROP TABLE patient_clinical_profiles');
    }

    /** @param  list<array{key: string, label: string}>  $fields */
    private function generalSchema(array $fields): void
    {
        $definition = DB::table('form_definitions as f')
            ->join('specialty_templates as t', 't.id', '=', 'f.template_id')
            ->where('t.key', 'general')->whereNull('t.org_id')->where('f.is_current', true)
            ->sole(['f.id']);
        DB::table('form_definitions')->where('id', $definition->id)
            ->update(['schema' => json_encode(['fields' => $fields], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)]);
    }
};

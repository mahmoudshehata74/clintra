<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The system specialty forms (docs/design-phase-2-4.md, P6;
 * docs/schema.md's v35 additions): `dental` and `physiotherapy`, each a
 * specialty_templates row and its first form_definitions row (schema version
 * 2), with the fixed ids contract/reference-data.json holds — seeded as
 * 2026_09_11_170032 seeded `general`, through the owner-only reference-data
 * policies, so a database migrated before them gets them too.
 *
 * And which form a doctor fills: `practitioners.specialty_id` joins
 * clintra_app's column UPDATE grant (000083), the owner's choice in
 * الإعدادات ← الأطباء (SyncOpApplier's profile rule checks it).
 */
return new class extends Migration
{
    private const KEYS = ['dental', 'physiotherapy'];

    public function up(): void
    {
        $data = json_decode(file_get_contents(base_path('../contract/reference-data.json')), true, flags: JSON_THROW_ON_ERROR);
        $templates = array_values(array_filter($data['specialty_templates'], fn (array $row) => in_array($row['key'], self::KEYS, true)));
        $ids = array_column($templates, 'id');
        foreach ($templates as $template) {
            DB::table('specialty_templates')->upsert([$template], uniqueBy: ['id'], update: array_keys($template));
        }
        foreach ($data['form_definitions'] as $definition) {
            if (in_array($definition['template_id'], $ids, true)) {
                DB::table('form_definitions')->upsert([[...$definition, 'schema' => json_encode($definition['schema'], JSON_UNESCAPED_UNICODE)]],
                    uniqueBy: ['id'], update: ['template_id', 'version', 'is_current', 'schema']);
            }
        }

        DB::statement('GRANT UPDATE (specialty_id) ON practitioners TO clintra_app');
    }

    public function down(): void
    {
        DB::statement('REVOKE UPDATE (specialty_id) ON practitioners FROM clintra_app');
        $data = json_decode(file_get_contents(base_path('../contract/reference-data.json')), true, flags: JSON_THROW_ON_ERROR);
        $ids = array_column(array_filter($data['specialty_templates'], fn (array $row) => in_array($row['key'], self::KEYS, true)), 'id');
        // A doctor still assigned one of them keeps down() from removing it (the foreign key refuses).
        DB::table('form_definitions')->whereIn('template_id', $ids)->delete();
        DB::table('specialty_templates')->whereIn('id', $ids)->delete();
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Add optional measurement metadata to the existing general form identifier.
 * The form data remains valid and synced against the same identifier on older devices.
 */
return new class extends Migration
{
    public function up(): void
    {
        $definition = DB::table('form_definitions as f')
            ->join('specialty_templates as t', 't.id', '=', 'f.template_id')
            ->where('t.key', 'general')->whereNull('t.org_id')->where('f.is_current', true)
            ->sole(['f.id']);
        $reference = json_decode(file_get_contents(base_path('../contract/reference-data.json')), true, flags: JSON_THROW_ON_ERROR);
        $schema = $reference['form_definitions'][0]['schema'];
        DB::table('form_definitions')->where('id', $definition->id)
            ->update(['schema' => json_encode($schema, JSON_THROW_ON_ERROR)]);
    }

    public function down(): void
    {
        $definition = DB::table('form_definitions as f')
            ->join('specialty_templates as t', 't.id', '=', 'f.template_id')
            ->where('t.key', 'general')->whereNull('t.org_id')->where('f.is_current', true)
            ->sole(['f.id']);
        DB::table('form_definitions')->where('id', $definition->id)
            ->update(['schema' => json_encode(['fields' => [
                ['key' => 'complaint', 'label' => 'الشكوى الرئيسية'],
                ['key' => 'diagnosis', 'label' => 'التشخيص'],
            ]], JSON_THROW_ON_ERROR)]);
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Add optional measurement metadata to the existing general form identifier.
 * The form data remains valid and synced against the same identifier on older devices.
 */
return new class extends Migration
{
    private const GENERAL_SCHEMA = <<<'JSON'
        {
          "fields": [
            { "key": "systolic", "label": "الضغط الانقباضي" },
            { "key": "diastolic", "label": "الضغط الانبساطي" },
            { "key": "pulse", "label": "النبض" },
            { "key": "temperature", "label": "الحرارة" },
            { "key": "weight", "label": "الوزن" },
            { "key": "height", "label": "الطول" },
            { "key": "complaint", "label": "الشكوى الرئيسية" },
            { "key": "diagnosis", "label": "التشخيص" }
          ]
        }
        JSON;

    public function up(): void
    {
        $definition = DB::table('form_definitions as f')
            ->join('specialty_templates as t', 't.id', '=', 'f.template_id')
            ->where('t.key', 'general')->whereNull('t.org_id')->where('f.is_current', true)
            ->sole(['f.id']);
        DB::table('form_definitions')->where('id', $definition->id)
            ->update(['schema' => self::GENERAL_SCHEMA]);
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

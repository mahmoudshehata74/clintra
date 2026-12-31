<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The live turn's two templates (TURN.md, part 3; screen 34): `turn_near`
 * ("دورك قرّب") and `doctor_late` ("الدكتور اتأخر"), sent from the day
 * screen and editable like the others. Both join the CHECK lists of
 * messages.template_key and message_templates.key (SyncableTables's lists).
 */
return new class extends Migration
{
    private const BEFORE = ['booking_confirmation', 'appointment_reminder', 'post_visit_followup',
        'care_plan_session_reminder', 'balance_reminder', 'followup_due'];

    private const TURN = ['turn_near', 'doctor_late'];

    public function up(): void
    {
        $this->templateKeys([...self::BEFORE, ...self::TURN], '');
    }

    public function down(): void
    {
        // Rows already written with the turn's keys stay; only new ones are held to the shorter list.
        $this->templateKeys(self::BEFORE, ' NOT VALID');
    }

    /** @param  list<string>  $editable  every key an organization may override; messages also take "custom" */
    private function templateKeys(array $editable, string $validity): void
    {
        $quoted = fn (array $values) => implode(', ', array_map(fn (string $value) => "'{$value}'", $values));
        DB::statement('ALTER TABLE messages DROP CONSTRAINT messages_template_key_check');
        DB::statement('ALTER TABLE messages ADD CONSTRAINT messages_template_key_check CHECK (template_key IN ('.$quoted([...$editable, 'custom']).'))'.$validity);
        DB::statement('ALTER TABLE message_templates DROP CONSTRAINT message_templates_key_check');
        DB::statement('ALTER TABLE message_templates ADD CONSTRAINT message_templates_key_check CHECK (key IN ('.$quoted($editable).'))'.$validity);
    }
};

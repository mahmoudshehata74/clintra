<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A care plan stores only active or stopped, a session only planned or
 * skipped: every other state (completed, stalled, done, booked, suggested) is
 * derived on the device (docs/schema.md's v20 additions). The sync applier
 * already refuses any other value (care_plan_invalid,
 * SyncableTables::CARE_PLAN_STATUSES); the database now holds the same rule,
 * as it does for the other status columns (audit BACKLOG #93 L-2).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE care_plans ADD CONSTRAINT care_plans_status_check CHECK (status IN ('active', 'stopped'));
            ALTER TABLE care_plan_items ADD CONSTRAINT care_plan_items_status_check CHECK (status IN ('planned', 'skipped'));
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE care_plan_items DROP CONSTRAINT care_plan_items_status_check;
            ALTER TABLE care_plans DROP CONSTRAINT care_plans_status_check;
            SQL);
    }
};

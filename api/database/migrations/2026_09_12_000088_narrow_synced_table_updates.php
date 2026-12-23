<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * clintra_app updates the synced tables only through the sync applier, which
 * writes only the columns the role may update: a pushed update that carries
 * a fixed column's stored value leaves it alone, one that would change it is
 * refused (column_not_writable). 000083 narrowed memberships and
 * practitioners; this narrows the rest. A device could otherwise rewrite who
 * recorded a prescription or payment and when, move a prescription, invoice
 * or payment to another patient, visit or invoice, or rewrite a payment.
 *
 * Each table keeps UPDATE on exactly the columns the web client changes in an
 * update (every update path in web/src/db, and the columns its 1,899 unit
 * tests saw change, audit 2026-12-23). Tables the client never updates
 * (payments, membership links, messages apart from marking sent) keep none
 * or only that one. Visits keep patient_id, created_by and created_at: a new
 * booking reuses a freed slot's row (db/visitBooking.ts, db/visitMove.ts).
 */
return new class extends Migration
{
    /** table => columns clintra_app may still update; every other column is fixed. */
    private const WRITABLE = [
        'care_plan_items' => ['visit_id', 'min_gap_days', 'depends_on_item_id', 'price', 'status'],
        'care_plans' => ['practitioner_id', 'goal', 'diagnosis', 'planned_count', 'total_price', 'paid', 'status', 'started_at', 'expected_end'],
        'cash_close' => ['total_expected', 'total_collected', 'difference', 'difference_note', 'closed_by', 'closed_at', 'opening_amount'],
        'day_state' => ['delay_minutes', 'is_closed', 'avg_consult_minutes'],
        'invoice_items' => ['service_id', 'description', 'qty', 'unit_price', 'total'],
        'invoices' => ['total', 'paid', 'status'],
        'membership_locations' => [],
        'membership_practitioners' => [],
        'message_templates' => ['body', 'updated_by', 'updated_at'],
        'messages' => ['marked_sent_at'],
        'patients' => ['full_name', 'phone', 'gender', 'birth_year', 'note', 'archived_at'],
        'payments' => [],
        'prescription_items' => ['name', 'form', 'instructions', 'duration', 'note', 'position'],
        'prescriptions' => ['diagnosis', 'printed_at'],
        'schedule_exceptions' => ['date', 'type', 'start_time', 'end_time', 'shift_minutes', 'reason'],
        'schedules' => ['start_time', 'end_time', 'mode', 'slot_minutes', 'max_capacity', 'resource_count', 'next_mode', 'next_mode_from'],
        'service_price_overrides' => ['price'],
        'services' => ['name', 'duration_minutes', 'default_price', 'is_active'],
        'visit_form_data' => ['data'],
        'visits' => ['patient_id', 'service_id', 'care_plan_item_id', 'position', 'scheduled_at', 'unique_scheduled_at', 'status',
            'is_overbooked', 'source', 'arrived_at', 'started_at', 'ended_at', 'cancel_reason', 'rescheduled_from', 'created_by',
            'created_at', 'note'],
    ];

    public function up(): void
    {
        foreach (self::WRITABLE as $table => $columns) {
            DB::statement("REVOKE UPDATE ON {$table} FROM clintra_app");
            if ($columns !== []) {
                DB::statement('GRANT UPDATE ('.implode(', ', $columns).") ON {$table} TO clintra_app");
            }
        }
    }

    public function down(): void
    {
        foreach (self::WRITABLE as $table => $columns) {
            if ($columns !== []) {
                DB::statement('REVOKE UPDATE ('.implode(', ', $columns).") ON {$table} FROM clintra_app");
            }
            DB::statement("GRANT UPDATE ON {$table} TO clintra_app");
        }
    }
};

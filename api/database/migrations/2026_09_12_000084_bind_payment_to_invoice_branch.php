<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A payment belongs to its invoice's branch: payments (invoice_id,
 * location_id) references invoices (id, location_id). Row level security
 * only held each to the organization, so a payment could name an invoice of
 * another branch of the same organization; the sync applier refuses that
 * too (payment_location_mismatch).
 *
 * Existing data: the migration counts payments whose branch differs from
 * their invoice's, as clintra_rls (which bypasses row level security) with
 * SELECT on exactly those columns for this step only, and stops without
 * changing anything while one exists.
 */
return new class extends Migration
{
    public function up(): void
    {
        $granted = [];
        foreach (['payments' => ['invoice_id', 'location_id'], 'invoices' => ['id', 'location_id']] as $table => $columns) {
            foreach ($columns as $column) {
                if (! DB::selectOne("SELECT has_column_privilege('clintra_rls', ?::regclass, ?, 'SELECT') AS ok", [$table, $column])->ok) {
                    $granted[] = "SELECT ({$column}) ON {$table}";
                }
            }
        }
        foreach ($granted as $grant) {
            DB::statement("GRANT {$grant} TO clintra_rls");
        }
        DB::unprepared(<<<'SQL'
            SET ROLE clintra_rls;
            DO $$
            DECLARE v_mismatched bigint;
            BEGIN
                SELECT count(*) INTO v_mismatched FROM payments p JOIN invoices i ON i.id = p.invoice_id
                WHERE p.location_id <> i.location_id;
                IF v_mismatched > 0 THEN
                    RAISE EXCEPTION 'payments: % payment(s) are recorded at another branch than their invoice; nothing was changed', v_mismatched
                        USING HINT = 'Correct those payments'' location_id to their invoice''s by hand, then run the migration again.';
                END IF;
            END
            $$;
            RESET ROLE;
            SQL);
        foreach ($granted as $grant) {
            DB::statement("REVOKE {$grant} FROM clintra_rls");
        }

        DB::unprepared(<<<'SQL'
            ALTER TABLE invoices ADD CONSTRAINT invoices_id_location_id_unique UNIQUE (id, location_id);
            ALTER TABLE payments DROP CONSTRAINT payments_invoice_id_foreign, ADD CONSTRAINT payments_invoice_id_foreign
                FOREIGN KEY (invoice_id, location_id) REFERENCES invoices (id, location_id) ON DELETE RESTRICT;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE payments DROP CONSTRAINT payments_invoice_id_foreign, ADD CONSTRAINT payments_invoice_id_foreign
                FOREIGN KEY (invoice_id) REFERENCES invoices (id) ON DELETE RESTRICT;
            ALTER TABLE invoices DROP CONSTRAINT invoices_id_location_id_unique;
            SQL);
    }
};

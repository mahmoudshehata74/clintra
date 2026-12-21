<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A payment's amount is more than zero (payments_amount_positive). The app
 * never records anything else — there are no refunds — and the sync
 * applier refuses it too (payment_amount_invalid); a pushed payment of zero
 * or less used to be stored and counted in the day's cash.
 *
 * Existing data: the migration counts payments of zero or less, as
 * clintra_rls (which bypasses row level security) with SELECT on that
 * column for this step only, and stops without changing anything while one
 * exists.
 */
return new class extends Migration
{
    public function up(): void
    {
        $grant = ! DB::selectOne("SELECT has_column_privilege('clintra_rls', 'payments', 'amount', 'SELECT') AS ok")->ok;
        if ($grant) {
            DB::statement('GRANT SELECT (amount) ON payments TO clintra_rls');
        }
        DB::unprepared(<<<'SQL'
            SET ROLE clintra_rls;
            DO $$
            DECLARE v_invalid bigint;
            BEGIN
                SELECT count(*) INTO v_invalid FROM payments WHERE amount <= 0;
                IF v_invalid > 0 THEN
                    RAISE EXCEPTION 'payments: % payment(s) have an amount of zero or less; nothing was changed', v_invalid
                        USING HINT = 'Correct or remove those payments by hand, then run the migration again.';
                END IF;
            END
            $$;
            RESET ROLE;
            SQL);
        if ($grant) {
            DB::statement('REVOKE SELECT (amount) ON payments FROM clintra_rls');
        }

        DB::statement('ALTER TABLE payments ADD CONSTRAINT payments_amount_positive CHECK (amount > 0)');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE payments DROP CONSTRAINT payments_amount_positive');
    }
};

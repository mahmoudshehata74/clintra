<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * clintra_app updates memberships and practitioners only through the sync
 * applier, which now writes only the columns the role may update and leaves
 * the others alone when an op carries their stored values. So the role
 * keeps UPDATE on the columns devices change and loses it on the fixed ones:
 * a membership's user, organization and doctor link (the link changes
 * through set_member_practitioner, a definer function), a practitioner's
 * organization, user, specialty and status (the panel's definer functions).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            REVOKE UPDATE ON memberships FROM clintra_app;
            REVOKE UPDATE (user_id, org_id, practitioner_id) ON memberships FROM clintra_app;
            GRANT UPDATE (display_name, is_active, location_scope, permissions, pin_hash, pin_salt, practitioner_scope, role)
                ON memberships TO clintra_app;

            REVOKE UPDATE ON practitioners FROM clintra_app;
            GRANT UPDATE (full_name, title, syndicate_number) ON practitioners TO clintra_app;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            REVOKE UPDATE (full_name, title, syndicate_number) ON practitioners FROM clintra_app;
            GRANT UPDATE ON practitioners TO clintra_app;

            GRANT UPDATE (user_id, org_id, practitioner_id) ON memberships TO clintra_app;
            SQL);
    }
};

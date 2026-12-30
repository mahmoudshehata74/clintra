<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The patient's link page is the only database path reachable from the
 * internet without a clinic's token. Its functions, link_page() and
 * link_respond(), move from clintra_jobs (which also owns the worker's claim
 * functions) to their own owner, clintra_links (api/scripts/provision-feature-roles.sql):
 * NOLOGIN BYPASSRLS, holding exactly the columns those two bodies use. What
 * only they used is taken back from clintra_jobs.
 */
return new class extends Migration
{
    private const LINK_GRANTS = <<<'SQL'
        SELECT (id, org_id, visit_id, token_hash, expires_at, created_by, created_at) ON visit_links;
        SELECT (id, location_id, status, visit_date, scheduled_at, created_at) ON visits;
        SELECT (id, name) ON organizations;
        SELECT (id, name, phone) ON locations;
        SELECT (id, visit_id, response, created_at), INSERT (id, org_id, visit_id, link_id, response, created_at) ON visit_responses;
        INSERT (op_id, org_id, entity, entity_id, rev, actor_membership_id, device_id, applied_at, client_created_at) ON sync_ledger
        SQL;

    /** What the link functions alone used of clintra_jobs' grants (the message functions use the rest). */
    private const JOBS_LINK_ONLY = <<<'SQL'
        SELECT (visit_id, token_hash, expires_at, created_at) ON visit_links;
        SELECT (name) ON locations;
        SELECT (id, visit_id, response, created_at) ON visit_responses
        SQL;

    public function up(): void
    {
        foreach ($this->statements(self::LINK_GRANTS) as $grant) {
            DB::statement("GRANT {$grant} TO clintra_links");
        }
        DB::unprepared(<<<'SQL'
            GRANT CREATE ON SCHEMA public TO clintra_links;
            ALTER FUNCTION link_page(text) OWNER TO clintra_links;
            ALTER FUNCTION link_respond(text, text) OWNER TO clintra_links;
            REVOKE CREATE ON SCHEMA public FROM clintra_links;
            SQL);
        foreach ($this->statements(self::JOBS_LINK_ONLY) as $grant) {
            DB::statement("REVOKE {$grant} FROM clintra_jobs");
        }
    }

    public function down(): void
    {
        foreach ($this->statements(self::JOBS_LINK_ONLY) as $grant) {
            DB::statement("GRANT {$grant} TO clintra_jobs");
        }
        DB::unprepared(<<<'SQL'
            GRANT CREATE ON SCHEMA public TO clintra_jobs;
            ALTER FUNCTION link_page(text) OWNER TO clintra_jobs;
            ALTER FUNCTION link_respond(text, text) OWNER TO clintra_jobs;
            REVOKE CREATE ON SCHEMA public FROM clintra_jobs;
            SQL);
        foreach ($this->statements(self::LINK_GRANTS) as $grant) {
            DB::statement("REVOKE {$grant} FROM clintra_links");
        }
    }

    /** @return list<string> */
    private function statements(string $list): array
    {
        return array_map('trim', explode(';', $list));
    }
};

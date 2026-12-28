<?php

use App\Support\Migrations\EnablesRowLevelSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Attachments (docs/design-phase-2-4.md, P7; docs/schema.md's v36
 * additions; screen 29).
 *
 * - `attachments`: the metadata of a patient's photo, x-ray, lab result,
 *   report or other file, synced like every table (a client-made uuid,
 *   composite keys to the row's organization, rev with enforce_row_rev(),
 *   FORCE RLS). Organization-wide like the patient it belongs to and the
 *   clinical profile (any member of the clinic sees that a file exists, its
 *   title, kind and date; reading its bytes is the endpoint's own rule). Only
 *   title, kind, taken_on and the removal columns change; never deleted.
 * - `attachment_files`: the bytes and the thumbnail, one row per attachment,
 *   never synced and never in a bootstrap — written and read only by the
 *   attachment endpoints (AttachmentFileController behind
 *   App\Support\Attachments\AttachmentStore). In Postgres on purpose: the
 *   backups, the restore drill and tenant isolation cover it with nothing
 *   new to run. FORCE RLS on the organization; clintra_app may insert a row
 *   and add its thumbnail, never change or delete the bytes.
 */
return new class extends Migration
{
    use EnablesRowLevelSecurity;

    /** The columns a device changes on an attachment (SyncedFixedColumnsTest reads this list). */
    public const WRITABLE = ['title', 'kind', 'taken_on', 'removed_at', 'removed_by'];

    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE attachments (
                id uuid PRIMARY KEY,
                org_id uuid NOT NULL REFERENCES organizations (id) ON DELETE RESTRICT,
                location_id uuid NOT NULL,
                patient_id uuid NOT NULL,
                visit_id uuid NULL,
                kind text NOT NULL,
                title text NOT NULL,
                taken_on date NOT NULL,
                mime text NOT NULL,
                size_bytes integer NOT NULL,
                sha256 text NOT NULL,
                width integer NULL,
                height integer NULL,
                has_thumb boolean NOT NULL DEFAULT false,
                created_by uuid NOT NULL,
                created_at timestamptz NOT NULL,
                removed_at timestamptz NULL,
                removed_by uuid NULL,
                rev integer NOT NULL DEFAULT 1,
                CONSTRAINT attachments_id_org_id_unique UNIQUE (id, org_id),
                CONSTRAINT attachments_location_id_foreign FOREIGN KEY (location_id, org_id)
                    REFERENCES locations (id, org_id) ON DELETE RESTRICT,
                CONSTRAINT attachments_patient_id_foreign FOREIGN KEY (patient_id, org_id)
                    REFERENCES patients (id, org_id) ON DELETE RESTRICT,
                CONSTRAINT attachments_visit_id_foreign FOREIGN KEY (visit_id, org_id)
                    REFERENCES visits (id, org_id) ON DELETE RESTRICT,
                CONSTRAINT attachments_created_by_foreign FOREIGN KEY (created_by, org_id)
                    REFERENCES memberships (id, org_id) ON DELETE RESTRICT,
                CONSTRAINT attachments_removed_by_foreign FOREIGN KEY (removed_by, org_id)
                    REFERENCES memberships (id, org_id) ON DELETE RESTRICT,
                CONSTRAINT attachments_kind_check CHECK (kind IN ('photo', 'xray', 'lab', 'report', 'other')),
                CONSTRAINT attachments_title_check CHECK (title = btrim(title) AND char_length(title) BETWEEN 1 AND 120),
                CONSTRAINT attachments_mime_check CHECK (mime IN ('image/jpeg', 'image/png', 'image/webp', 'application/pdf')),
                CONSTRAINT attachments_size_check CHECK (size_bytes BETWEEN 1 AND 8388608),
                CONSTRAINT attachments_sha256_check CHECK (sha256 ~ '^[0-9a-f]{64}$'),
                CONSTRAINT attachments_dimensions_check CHECK (
                    (width IS NULL AND height IS NULL) OR (width BETWEEN 1 AND 20000 AND height BETWEEN 1 AND 20000)
                ),
                -- Present: neither removal column. Removed: both.
                CONSTRAINT attachments_removed_check CHECK ((removed_at IS NULL) = (removed_by IS NULL))
            );
            CREATE INDEX attachments_org_id_index ON attachments (org_id);
            CREATE INDEX attachments_location_id_index ON attachments (location_id);
            CREATE INDEX attachments_patient_id_index ON attachments (patient_id);
            CREATE INDEX attachments_visit_id_index ON attachments (visit_id);
            CREATE INDEX attachments_created_by_index ON attachments (created_by);
            CREATE INDEX attachments_removed_by_index ON attachments (removed_by);
            CREATE TRIGGER attachments_enforce_rev BEFORE INSERT OR UPDATE ON attachments
                FOR EACH ROW EXECUTE FUNCTION enforce_row_rev();

            CREATE TABLE attachment_files (
                attachment_id uuid PRIMARY KEY,
                org_id uuid NOT NULL REFERENCES organizations (id) ON DELETE RESTRICT,
                content bytea NOT NULL,
                thumb bytea NULL,
                uploaded_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT attachment_files_attachment_id_foreign FOREIGN KEY (attachment_id, org_id)
                    REFERENCES attachments (id, org_id) ON DELETE RESTRICT,
                CONSTRAINT attachment_files_content_check CHECK (octet_length(content) BETWEEN 1 AND 8388608),
                CONSTRAINT attachment_files_thumb_check CHECK (thumb IS NULL OR octet_length(thumb) BETWEEN 1 AND 61440)
            );
            CREATE INDEX attachment_files_org_id_index ON attachment_files (org_id);
            SQL);

        $this->enableRowLevelSecurity('attachments');
        DB::statement('CREATE POLICY attachments_scope ON attachments USING (org_id = current_org()) WITH CHECK (org_id = current_org())');
        DB::statement('REVOKE UPDATE, DELETE ON attachments FROM clintra_app');
        DB::statement('GRANT UPDATE ('.implode(', ', self::WRITABLE).') ON attachments TO clintra_app');

        $this->enableRowLevelSecurity('attachment_files');
        DB::statement('CREATE POLICY attachment_files_scope ON attachment_files USING (org_id = current_org()) WITH CHECK (org_id = current_org())');
        // The bytes are written once and never changed: only the thumbnail may be added later.
        DB::statement('REVOKE UPDATE, DELETE, TRUNCATE ON attachment_files FROM clintra_app');
        DB::statement('GRANT UPDATE (thumb) ON attachment_files TO clintra_app');
    }

    public function down(): void
    {
        DB::statement('DROP TABLE attachment_files');
        DB::statement('DROP TABLE attachments');
    }
};

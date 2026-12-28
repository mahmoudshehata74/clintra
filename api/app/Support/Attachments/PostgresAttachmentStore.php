<?php

namespace App\Support\Attachments;

use Illuminate\Support\Facades\DB;

/**
 * attachment_files (2026_09_12_000096_create_attachments_tables.php), read
 * and written on the request's own connection, so FORCE RLS keeps every
 * call to the caller's clinic.
 */
final class PostgresAttachmentStore implements AttachmentStore
{
    public function file(string $attachmentId): ?string
    {
        return $this->bytes(DB::table('attachment_files')->where('attachment_id', $attachmentId)->value('content'));
    }

    public function thumb(string $attachmentId): ?string
    {
        return $this->bytes(DB::table('attachment_files')->where('attachment_id', $attachmentId)->value('thumb'));
    }

    public function putFile(string $attachmentId, string $orgId, string $bytes): void
    {
        DB::insert('INSERT INTO attachment_files (attachment_id, org_id, content) VALUES (?, ?, decode(?, \'base64\'))',
            [$attachmentId, $orgId, base64_encode($bytes)]);
    }

    public function putThumb(string $attachmentId, string $bytes): void
    {
        DB::update('UPDATE attachment_files SET thumb = decode(?, \'base64\') WHERE attachment_id = ?', [base64_encode($bytes), $attachmentId]);
    }

    /** The recorded sizes of the clinic's stored files (as the panel counts them; thumbnails left out). */
    public function usedBytes(): int
    {
        return (int) DB::selectOne('SELECT coalesce(sum(a.size_bytes), 0) AS used FROM attachments a JOIN attachment_files f ON f.attachment_id = a.id')->used;
    }

    /** PDO hands bytea back as a stream or a string. */
    private function bytes(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return is_resource($value) ? stream_get_contents($value) : (string) $value;
    }
}

<?php

namespace App\Support\Attachments;

/**
 * Where an attachment's bytes live (docs/design-phase-2-4.md, P7). One small
 * interface, so moving the bytes to object storage later touches one class:
 * today PostgresAttachmentStore, the attachment_files table under the
 * caller's RLS session.
 */
interface AttachmentStore
{
    /** The stored file's bytes, or null when none was uploaded yet. */
    public function file(string $attachmentId): ?string;

    /** The stored thumbnail's bytes, or null. */
    public function thumb(string $attachmentId): ?string;

    /** Stores the file once; a second call is refused by the caller before it gets here. */
    public function putFile(string $attachmentId, string $orgId, string $bytes): void;

    /** Adds or replaces the thumbnail of a stored file. */
    public function putThumb(string $attachmentId, string $bytes): void;

    /** Bytes of files stored for the calling clinic, for its quota. */
    public function usedBytes(): int;
}

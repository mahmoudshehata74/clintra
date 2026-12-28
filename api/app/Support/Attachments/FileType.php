<?php

namespace App\Support\Attachments;

/**
 * An attachment's type read from its first bytes, never from a header the
 * client sends (docs/design-phase-2-4.md, P7): JPEG, PNG, WebP or PDF.
 */
final class FileType
{
    public static function sniff(string $bytes): ?string
    {
        return match (true) {
            str_starts_with($bytes, "\xFF\xD8\xFF") => 'image/jpeg',
            str_starts_with($bytes, "\x89PNG\r\n\x1A\n") => 'image/png',
            str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP' => 'image/webp',
            str_starts_with($bytes, '%PDF-') => 'application/pdf',
            default => null,
        };
    }
}

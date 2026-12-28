<?php

/*
 * Attachments (docs/design-phase-2-4.md, P7): the bytes one clinic may keep,
 * shown in plain words when an upload would pass it and on the panel's
 * clinic page.
 */
return [
    'quota_bytes' => (int) env('ATTACHMENTS_QUOTA_BYTES', 2 * 1024 * 1024 * 1024),
];

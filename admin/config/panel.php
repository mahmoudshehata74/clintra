<?php

$entries = static fn (string $name): array => array_values(array_filter(
    array_map('trim', explode(',', (string) env($name, ''))),
    static fn (string $value): bool => $value !== '',
));

return [
    'trusted_proxies' => $entries('ADMIN_TRUSTED_PROXIES'),
    'ip_allowlist' => $entries('ADMIN_IP_ALLOWLIST'),
    // Encrypts admin TOTP seeds at rest; sent to Postgres per call as a bound setting, never stored there.
    'totp_key' => env('PANEL_TOTP_KEY'),
    // A clinic's attachment quota (P7): the same setting the API refuses uploads by (api/config/attachments.php).
    'attachments_quota_bytes' => (int) env('ATTACHMENTS_QUOTA_BYTES', 2 * 1024 * 1024 * 1024),
];

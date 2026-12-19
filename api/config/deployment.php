<?php

return [
    'trusted_proxies' => array_values(array_filter(array_map('trim', explode(',', (string) env('TRUSTED_PROXIES', ''))), static fn (string $value): bool => $value !== '')),
    // Set only after the host's every-minute schedule:run job is installed.
    'scheduler_configured' => (bool) env('SCHEDULER_CONFIGURED', false),
    // GET /api/isolation-probe answers 404 unless this is on. Off unless set;
    // the production env templates set it to false explicitly.
    'isolation_probe' => (bool) env('ISOLATION_PROBE_ENABLED', false),
];

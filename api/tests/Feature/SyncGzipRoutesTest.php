<?php

// CompressSyncResponse (tests/Unit/CompressSyncResponseTest.php) on the bulk read routes only.
test('only the bulk read routes are gzipped: pull, bootstrap and audit pull', function () {
    $gzipped = collect(app('router')->getRoutes()->getRoutes())
        ->filter(fn ($route) => in_array('gzip', $route->gatherMiddleware(), true))
        ->map(fn ($route) => implode('|', $route->methods()).' '.$route->uri())->sort()->values()->all();

    expect($gzipped)->toBe(['GET|HEAD api/audit/pull', 'GET|HEAD api/sync/bootstrap', 'GET|HEAD api/sync/pull']);
});

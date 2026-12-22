<?php

// The API serves JSON only: the framework routes it never uses are not
// registered (config/sanctum.php routes, config/filesystems.php serve).

test('the unused Sanctum cookie and file routes are not found, and start no session', function (string $method, string $uri) {
    $response = $this->call($method, $uri);

    $response->assertNotFound()->assertJson(['error' => 'not_found']);
    expect($response->headers->getCookies())->toBe([]);
})->with([
    'csrf cookie' => ['GET', '/sanctum/csrf-cookie'],
    'file read' => ['GET', '/storage/anything.txt'],
    'file upload' => ['PUT', '/storage/anything.txt'],
]);

test('no registered route belongs to Sanctum\'s cookie flow or to file serving', function () {
    $uris = collect(app('router')->getRoutes()->getRoutes())->map(fn ($route) => $route->uri());

    expect($uris->filter(fn ($uri) => str_starts_with($uri, 'sanctum/') || str_starts_with($uri, 'storage/'))->all())->toBe([]);
});

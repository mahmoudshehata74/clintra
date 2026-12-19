<?php

use Illuminate\Support\Facades\Route;

// bootstrap/app.php: ValidationException and AuthenticationException must
// render as 422/401 respectively, not fall through to the generic
// Throwable handler's 500 (neither has a getStatusCode() method, so both
// used to render as a bare "server_error" 500).
test('AuthenticationException renders as 401 JSON, not 500', function () {
    // auth:sanctum throws a real Illuminate\Auth\AuthenticationException for
    // an unauthenticated request. No API route uses that guard any more
    // (GET /api/user was removed), so this test registers one of its own.
    Route::middleware(['api', 'auth:sanctum'])->get('/api/__exception-handling-auth', fn () => 'unreachable');
    $response = $this->getJson('/api/__exception-handling-auth');

    $response->assertStatus(401);
    $response->assertJson(['error' => 'unauthenticated']);
});

test('ValidationException renders as 422 JSON, not 500', function () {
    $response = $this->postJson('/api/devices/register', []);

    $response->assertStatus(422);
    $response->assertJson(['error' => 'validation_failed']);
    $response->assertJsonStructure(['error', 'message', 'errors']);
});

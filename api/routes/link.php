<?php

use App\Http\Controllers\LinkPageController;
use Illuminate\Support\Facades\Route;

// The patient's page behind a message's confirmation link (P9) — see
// App\Http\Controllers\LinkPageController. Outside the web group on purpose:
// no session, no cookie, no CSRF token (the page holds nothing to protect
// but the token in its own address). Throttled by address and by token.
Route::middleware(['throttle:link-address', 'throttle:link-token'])->group(function () {
    Route::get('/r/{token}', [LinkPageController::class, 'show']);
    Route::post('/r/{token}', [LinkPageController::class, 'respond']);
});

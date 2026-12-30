<?php

use App\Http\Controllers\AttachmentFileController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\DeviceAuditController;
use App\Http\Controllers\DeviceRegistrationController;
use App\Http\Controllers\DeploymentProbeController;
use App\Http\Controllers\FormsController;
use App\Http\Controllers\IdentityRolloutController;
use App\Http\Controllers\InitialOwnerPinController;
use App\Http\Controllers\OwnerSetupController;
use App\Http\Controllers\ReviewController;
use App\Http\Controllers\StaffController;
use App\Http\Controllers\StaffIdentityController;
use App\Http\Controllers\SupportController;
use App\Http\Controllers\SyncBootstrapController;
use App\Http\Controllers\SyncPullController;
use App\Http\Controllers\SyncPushController;
use App\Http\Controllers\WhatsAppWebhookController;
use Illuminate\Support\Facades\Route;

// No auth middleware: this endpoint IS how a device gets its first
// credential — see App\Http\Controllers\DeviceRegistrationController.
// Already rate-limited inside the controller itself (per address — IPv6 by
// /64 — and per keyed hash of the submitted code, 5 failures/15 minutes,
// cleared on success, plus a global cap per minute; docs/deployment.md's
// "Rate limiting") — deliberately not also wrapped in a throttle: middleware
// here, which would be a second, cruder limiter stacked in front of a
// more specific one, and could shadow its distinct
// {"error":"too_many_attempts",...} response with Laravel's own generic
// 429 shape the moment the blunter counter tripped first.
Route::post('/devices/register', [DeviceRegistrationController::class, 'register']);
Route::post('/support/exchange', [SupportController::class, 'exchange']);
Route::middleware(['membership', 'throttle:auth', 'person:enforced'])
    ->post('/support/codes', [SupportController::class, 'codes']);
Route::middleware(['membership', 'throttle:auth', 'person:enforced'])
    ->post('/support/devices/{device}/end', [SupportController::class, 'end']);

// Matches SyncTransport.pushOps/pullSince (web/src/sync/transport.ts)
// exactly — see App\Http\Controllers\SyncPushController/SyncPullController.
// Both behind `membership`, on the ordinary RLS-bound connection.
// throttle:sync is token-keyed, not IP-keyed — see
// App\Providers\AppServiceProvider's own comment for why.
Route::middleware(['membership', 'throttle:sync'])->post('/sync/push', [SyncPushController::class, 'push']);
Route::middleware(['membership', 'throttle:sync', 'gzip'])->get('/sync/pull', [SyncPullController::class, 'pull']);

// A fresh device's fast path to a usable day screen — see
// App\Support\Sync\SyncBootstrapPuller's own doc comment. Additive only:
// GET /sync/pull above is completely unchanged by this route's existence.
Route::middleware(['membership', 'throttle:sync', 'gzip'])->get('/sync/bootstrap', [SyncBootstrapController::class, 'bootstrap']);

// Adding a staff member happens on the server, online only — see
// App\Http\Controllers\StaffController. Same middleware as sync.
Route::middleware(['membership', 'throttle:sync', 'person:enforced'])->post('/staff', [StaffController::class, 'store']);
Route::middleware(['membership', 'throttle:sync', 'person:enforced'])
    ->put('/staff/{membership}/practitioner', [StaffController::class, 'setPractitioner']);

// A clinic's own specialty forms, online only — see
// App\Http\Controllers\FormsController.
Route::middleware(['membership', 'throttle:sync', 'person:enforced'])->post('/forms', [FormsController::class, 'publish']);
Route::middleware(['membership', 'throttle:sync', 'person:enforced'])
    ->post('/forms/{template}/archive', [FormsController::class, 'archive']);

// An attachment's bytes (P7), never synced — see
// App\Http\Controllers\AttachmentFileController.
Route::middleware(['membership', 'throttle:attachments', 'person:enforced'])->group(function () {
    Route::put('/attachments/{attachment}/file', [AttachmentFileController::class, 'putFile']);
    Route::put('/attachments/{attachment}/thumb', [AttachmentFileController::class, 'putThumb']);
    Route::get('/attachments/{attachment}/file', [AttachmentFileController::class, 'getFile']);
    Route::get('/attachments/{attachment}/thumb', [AttachmentFileController::class, 'getThumb']);
});

// The WhatsApp Cloud API webhook (P9): no device token — Meta signs each
// event with the app secret. See App\Http\Controllers\WhatsAppWebhookController.
Route::middleware('throttle:whatsapp-webhook')->group(function () {
    Route::get('/webhooks/whatsapp', [WhatsAppWebhookController::class, 'verify']);
    Route::post('/webhooks/whatsapp', [WhatsAppWebhookController::class, 'receive']);
});

// The visit review (P10, AI.md), online only and never synced — see
// App\Http\Controllers\ReviewController.
Route::middleware(['membership', 'throttle:reviews', 'person:enforced'])->group(function () {
    Route::get('/reviews/settings', [ReviewController::class, 'settings']);
    Route::post('/visits/{visit}/reviews', [ReviewController::class, 'store']);
    Route::get('/visits/{visit}/reviews', [ReviewController::class, 'index']);
    Route::get('/reviews/{review}', [ReviewController::class, 'show']);
    Route::post('/reviews/{review}/cancel', [ReviewController::class, 'cancel']);
    Route::post('/reviews/{review}/marks', [ReviewController::class, 'mark']);
});

// Identity (docs/design-identity-permissions.md, 6.5, and its "A1
// decisions"): signing in, passwords, owner recovery, credentials and
// usernames. All behind the device token; `device.proof` needs the device
// key's proof once the device has one; `person:required` runs the request as
// the person whose key signed it, `person:enforced` does so only once the
// organization is enforced. See App\Http\Controllers\AuthController and
// StaffIdentityController.
Route::middleware(['membership', 'throttle:auth', 'device.proof'])->group(function () {
    Route::post('/auth/login', [AuthController::class, 'login'])->name('identity.login');
    Route::post('/auth/owner-recovery', [AuthController::class, 'recoverOwner'])->name('identity.recovery');
    Route::post('/auth/owner-setup', [OwnerSetupController::class, 'store']);
    Route::post('/auth/password', [AuthController::class, 'changePassword'])->middleware('person:required');
    Route::get('/auth/rollout', [IdentityRolloutController::class, 'show'])->middleware('person:required');
    Route::post('/auth/rollout/enable', [IdentityRolloutController::class, 'enable'])->middleware('person:required');
    Route::post('/staff/{membership}/password-reset', [StaffIdentityController::class, 'resetPassword'])->middleware('person:required');
    Route::delete('/staff/credentials/{credential}', [StaffIdentityController::class, 'revokeCredential'])->middleware('person:required');
    Route::get('/staff/credentials', [StaffIdentityController::class, 'credentials'])->middleware('person:required');
    Route::post('/staff/{membership}', [StaffIdentityController::class, 'setPermissions'])->middleware('person:required');
    Route::put('/staff/{membership}/username', [StaffIdentityController::class, 'setUsername'])->middleware('person:required');
});

// First activation: the owner has no person credential yet. The function
// checks the device token's active owner membership and writes the PIN once.
Route::middleware(['membership', 'throttle:auth'])->post('/auth/initial-pin', [InitialOwnerPinController::class, 'store']);

// Device audit rows up and down — see App\Http\Controllers\DeviceAuditController
// and docs/audit-sync.md. Same middleware as sync.
Route::middleware(['membership', 'throttle:sync'])->post('/audit/push', [DeviceAuditController::class, 'push']);
Route::middleware(['membership', 'throttle:sync', 'gzip'])->get('/audit/pull', [DeviceAuditController::class, 'pull']);

Route::get('/health', [DeploymentProbeController::class, 'health']);

// Verification-only route for the RLS isolation model (see
// api/docs/rls.md). Not a real entity endpoint — it exists so a human (or
// a verification script/test) can confirm the ApplyMembership middleware
// and current_setting('app.membership_id') round-trip correctly, and that
// a real RLS-scoped read through this connection sees only the caller's
// own org, end to end over HTTP. Answers 404 unless
// config('deployment.isolation_probe') turns it on (off in production env
// templates), and is throttled per token like sync.
Route::middleware(['isolation.probe', 'membership', 'throttle:sync'])
    ->get('/isolation-probe', [DeploymentProbeController::class, 'isolationProbe']);

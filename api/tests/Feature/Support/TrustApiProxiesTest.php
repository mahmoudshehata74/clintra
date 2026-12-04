<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    Route::get('/_trusted-proxy-test', fn (Request $request) => response()->json([
        'ip' => $request->ip(),
        'secure' => $request->isSecure(),
    ]));
});

test('unlisted peer cannot spoof client IP or scheme', function () {
    config(['deployment.trusted_proxies' => []]);
    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.10', 'HTTPS' => 'off'])
        ->withHeaders(['X-Forwarded-For' => '198.51.100.9', 'X-Forwarded-Proto' => 'https'])
        ->get('/_trusted-proxy-test')
        ->assertOk()->assertJson(['ip' => '192.0.2.10', 'secure' => false]);
});

test('explicitly listed proxy can forward client IP and scheme', function () {
    config(['deployment.trusted_proxies' => ['192.0.2.10']]);
    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.10', 'HTTPS' => 'off'])
        ->withHeaders(['X-Forwarded-For' => '198.51.100.9', 'X-Forwarded-Proto' => 'https'])
        ->get('/_trusted-proxy-test')
        ->assertOk()->assertJson(['ip' => '198.51.100.9', 'secure' => true]);
});

test('wildcard trusted proxy fails closed', function () {
    config(['deployment.trusted_proxies' => ['*']]);
    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.10', 'HTTPS' => 'off'])
        ->withHeaders(['X-Forwarded-For' => '198.51.100.9', 'X-Forwarded-Proto' => 'https'])
        ->get('/_trusted-proxy-test')
        ->assertStatus(500);
    expect(Request::getTrustedProxies())->toBe([]);
});

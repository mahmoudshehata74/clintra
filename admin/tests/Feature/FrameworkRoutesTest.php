<?php

use Illuminate\Support\Facades\DB;

/**
 * The panel uploads, previews, exports and imports nothing, and serves no
 * stored files. The endpoints the framework registers for those answer 404
 * for everyone, so they are no attack surface (local audit plan 4.7).
 */
beforeEach(function () { $this->fixture = panelFixtureCommand('create'); });
afterEach(function () {
    panelFixtureCommand('retire', $this->fixture['id']);
    DB::disconnect();
});

dataset('unused framework endpoints', [
    'livewire upload' => ['POST', '/livewire/upload-file'],
    'livewire preview' => ['GET', '/livewire/preview-file/x.png'],
    'filament export download' => ['GET', '/filament/exports/1/download'],
    'filament import failed rows' => ['GET', '/filament/imports/1/failed-rows/download'],
    'stored file' => ['GET', '/storage/x.txt'],
    'stored file upload' => ['PUT', '/storage/x.txt'],
]);

// The plain-text answer is the middleware's own: the framework's 404 page is HTML,
// so a route that merely failed to find its file would not pass.
test('an unused framework endpoint answers 404 to a guest', function (string $method, string $path) {
    $this->call($method, $path)->assertNotFound()
        ->assertHeader('Content-Type', 'text/plain; charset=UTF-8')->assertContent('Not Found');
})->with('unused framework endpoints');

test('an unused framework endpoint answers 404 to a signed-in admin', function (string $method, string $path) {
    $this->withSession(['platform_session_id' => $this->fixture['session']])->call($method, $path)->assertNotFound()
        ->assertHeader('Content-Type', 'text/plain; charset=UTF-8')->assertContent('Not Found');
})->with('unused framework endpoints');

test('the panel\'s own pages still answer', function () {
    $this->withSession(['platform_session_id' => $this->fixture['session']])->get('/panel/clinics')->assertOk();
    $this->get('/livewire/livewire.min.js')->assertOk();
});

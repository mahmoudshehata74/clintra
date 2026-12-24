<?php

use App\Http\Middleware\CompressSyncResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

function gzipThrough(string $acceptEncoding, $response): Symfony\Component\HttpFoundation\Response
{
    $request = Request::create('/api/sync/pull');
    if ($acceptEncoding !== '') {
        $request->headers->set('Accept-Encoding', $acceptEncoding);
    }

    return (new CompressSyncResponse)->handle($request, fn () => $response);
}

function syncPage(int $rows = 200): JsonResponse
{
    return new JsonResponse(['changes' => array_map(fn ($i) => [
        'entity' => 'visits', 'id' => sprintf('00000000-0000-4000-8000-%012d', $i), 'status' => 'completed',
        'patient_id' => '11111111-2222-4333-8444-555555555555', 'visit_date' => '2026-12-24',
    ], range(1, $rows)), 'next_cursor' => '123']);
}

test('a sync page is gzipped for a client that accepts it, and decompresses to the same JSON', function (string $header) {
    $original = syncPage()->getContent();
    $response = gzipThrough($header, syncPage());

    expect($response->headers->get('Content-Encoding'))->toBe('gzip')
        ->and($response->headers->get('Vary'))->toContain('Accept-Encoding')
        ->and((int) $response->headers->get('Content-Length'))->toBe(strlen($response->getContent()))
        ->and(gzdecode($response->getContent()))->toBe($original)
        ->and(strlen($response->getContent()))->toBeLessThan(intdiv(strlen($original), 5));
})->with(['plain' => ['gzip'], 'browser' => ['gzip, deflate, br, zstd'], 'weighted' => ['br;q=1.0, gzip;q=0.8'], 'wildcard' => ['*']]);

test('nothing is compressed without gzip, refused gzip, a small body or a body that is not JSON', function (string $header, Closure $make) {
    $response = $make();
    $before = $response->getContent();
    $after = gzipThrough($header, $response);

    expect($after->headers->has('Content-Encoding'))->toBeFalse()
        ->and($after->getContent())->toBe($before)
        ->and($after->headers->get('Vary'))->toContain('Accept-Encoding');
})->with([
    'no header' => ['', fn () => syncPage()],
    'other encodings only' => ['br, deflate', fn () => syncPage()],
    'gzip refused' => ['gzip;q=0, *', fn () => syncPage()],
    'everything refused' => ['*;q=0', fn () => syncPage()],
    'small body' => ['gzip', fn () => syncPage(1)],
    'not JSON' => ['gzip', fn () => new Response(str_repeat('a', 5000), 200, ['Content-Type' => 'text/plain'])],
]);

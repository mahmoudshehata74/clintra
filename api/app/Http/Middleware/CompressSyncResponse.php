<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gzips the JSON a device downloads in bulk (sync pull, bootstrap, audit
 * pull) when the client accepts it. A clinic's first sync reads the whole
 * clinic page by page over its own connection, and that JSON shrinks several
 * times over. Only these read routes: their bodies are clinic data and never
 * echo anything from the request, so compression reveals nothing; nginx
 * gzip stays off for the API, whose sign-in and registration answers carry
 * tokens (deploy/nginx/api.conf.template). Browsers decompress transparently.
 */
final class CompressSyncResponse
{
    /** Below this, gzip's header and the CPU cost outweigh the saving. */
    private const MIN_BYTES = 1024;

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $body = $response->getContent();

        if (! is_string($body) || strlen($body) < self::MIN_BYTES || $response->headers->has('Content-Encoding')
            || ! str_starts_with((string) $response->headers->get('Content-Type'), 'application/json')
            || ! self::acceptsGzip((string) $request->header('Accept-Encoding'))) {
            $response->headers->set('Vary', 'Accept-Encoding', false);

            return $response;
        }

        $compressed = gzencode($body, 6);
        if ($compressed === false) {
            return $response;
        }

        $response->setContent($compressed);
        $response->headers->set('Content-Encoding', 'gzip');
        $response->headers->set('Vary', 'Accept-Encoding', false);
        $response->headers->set('Content-Length', (string) strlen($compressed));

        return $response;
    }

    /** Whether the client takes gzip: its own entry decides, else "*"; q=0 means no. */
    private static function acceptsGzip(string $header): bool
    {
        $quality = [];
        foreach (explode(',', strtolower($header)) as $entry) {
            $parts = array_map('trim', explode(';', $entry));
            $q = 1.0;
            foreach (array_slice($parts, 1) as $parameter) {
                if (str_starts_with($parameter, 'q=')) {
                    $q = (float) substr($parameter, 2);
                }
            }
            $quality[$parts[0]] ??= $q;
        }

        return ($quality['gzip'] ?? $quality['*'] ?? 0.0) > 0.0;
    }
}

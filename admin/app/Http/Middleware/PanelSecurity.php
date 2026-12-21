<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;

final class PanelSecurity
{
    /**
     * Endpoints the framework registers for features the panel never uses
     * (file uploads and previews, exports, imports, serving stored files):
     * answered 404 for everyone, so they are no attack surface.
     */
    private const UNUSED_PATHS = [
        'livewire/upload-file', 'livewire/preview-file/*', 'filament/exports/*', 'filament/imports/*', 'storage/*',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $ranges = config('panel.ip_allowlist');
        $response = match (true) {
            $ranges !== [] && ! IpUtils::checkIp($request->ip(), $ranges) => new Response('Forbidden', 403, ['Content-Type' => 'text/plain; charset=UTF-8']),
            $request->is(...self::UNUSED_PATHS) => new Response('Not Found', 404, ['Content-Type' => 'text/plain; charset=UTF-8']),
            default => $next($request),
        };
        $response->headers->set('Content-Security-Policy', "default-src 'self'; script-src 'self' 'unsafe-inline' 'unsafe-eval'; style-src 'self' 'unsafe-inline'; font-src 'self'; img-src 'self' data:; connect-src 'self'; frame-ancestors 'none'; object-src 'none'; base-uri 'self'; form-action 'self'");
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Cache-Control', 'no-store, private, max-age=0');
        $response->headers->set('Pragma', 'no-cache');

        return $response;
    }
}

<?php

namespace App\Http\Middleware;

use App\Support\TrustedProxyConfiguration;
use Closure;
use Illuminate\Http\Request;

final class TrustApiProxies
{
    public function handle(Request $request, Closure $next)
    {
        $headers = Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_HOST | Request::HEADER_X_FORWARDED_PORT | Request::HEADER_X_FORWARDED_PROTO;
        $request::setTrustedProxies([], $headers);
        $proxies = config('deployment.trusted_proxies', []);
        TrustedProxyConfiguration::assertExplicit($proxies);

        // Explicit configuration only: no cloud-provider or calling-IP fallback.
        $request::setTrustedProxies($proxies, $headers);

        return $next($request);
    }
}

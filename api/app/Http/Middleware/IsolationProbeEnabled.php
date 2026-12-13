<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * GET /api/isolation-probe exists for deployment checks only. Unless
 * config('deployment.isolation_probe') is on it answers exactly as an unknown
 * route does, before the token is looked at.
 */
class IsolationProbeEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('deployment.isolation_probe')) {
            throw new NotFoundHttpException;
        }

        return $next($request);
    }
}

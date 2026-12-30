<?php

use App\Http\Middleware\ApplyMembership;
use App\Http\Middleware\CompressSyncResponse;
use App\Http\Middleware\IsolationProbeEnabled;
use App\Http\Middleware\RequireDeviceProofWhenBound;
use App\Http\Middleware\RequirePersonProof;
use App\Http\Middleware\TrustApiProxies;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: fn () => Illuminate\Support\Facades\Route::group([], base_path('routes/link.php')),
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Not global — see ApplyMembership's own doc comment. Attached
        // per-route-group as 'membership' until real auth replaces the
        // X-Membership-Id bridge.
        $middleware->alias([
            'membership' => ApplyMembership::class,
            'gzip' => CompressSyncResponse::class,
            'device.proof' => RequireDeviceProofWhenBound::class,
            'person' => RequirePersonProof::class,
            'isolation.probe' => IsolationProbeEnabled::class,
        ]);

        // Only explicit IPs/CIDRs in TRUSTED_PROXIES may supply forwarded
        // client identity. Empty means trust none; wildcards fail closed.
        $middleware->replace(TrustProxies::class, TrustApiProxies::class);

        // A device audit row is stored as the device wrote it: its records'
        // strings keep their spaces and an empty string stays "" (both
        // global input middlewares would otherwise rewrite them, and a
        // resend would no longer match the stored row — docs/audit-sync.md).
        $isAuditPush = fn (Request $request) => $request->is('api/audit/push');
        $middleware->trimStrings(except: [$isAuditPush]);
        $middleware->convertEmptyStringsToNull(except: [$isAuditPush]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // This is an API-only backend: every response is JSON, never an HTML error page.
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => true);

        $exceptions->render(function (NotFoundHttpException $e, Request $request) {
            return response()->json([
                'error' => 'not_found',
                'message' => 'لم يتم العثور على المورد',
            ], 404);
        });

        // Registered before the generic Throwable handler below — Laravel
        // uses the first registered handler whose type hint matches (via
        // instanceof), so a Throwable handler registered earlier would
        // shadow these unconditionally, since every exception is a
        // Throwable.
        $exceptions->render(function (ValidationException $e, Request $request) {
            return response()->json([
                'error' => 'validation_failed',
                'message' => 'بيانات غير صالحة',
                'errors' => $e->errors(),
            ], 422);
        });

        $exceptions->render(function (AuthenticationException $e, Request $request) {
            return response()->json([
                'error' => 'unauthenticated',
                'message' => 'يجب تسجيل الدخول',
            ], 401);
        });

        $exceptions->render(function (Throwable $e, Request $request) {
            $status = method_exists($e, 'getStatusCode') ? $e->getStatusCode() : 500;

            return response()->json([
                'error' => 'server_error',
                'message' => config('app.debug') ? $e->getMessage() : 'حدث خطأ في الخادم',
            ], $status);
        });
    })->create();

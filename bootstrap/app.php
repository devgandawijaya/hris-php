<?php

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use App\Http\Middleware\AssignRequestCorrelationId;
use App\Http\Middleware\IdentifyTenant;
use App\Http\Middleware\EnsureTenantAccess;
use App\Http\Middleware\EnsureCompanyAdminAccess;
use App\Http\Middleware\SuperAdminOnly;
use App\Http\Middleware\EnsurePlanFeatureAccess;
use App\Http\Middleware\EnforceCompanyIpWhitelist;
use App\Http\Middleware\AuthenticateMobileToken;
use Illuminate\Support\Facades\Route;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Auth\Middleware\Authorize;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\HandlePrecognitiveRequests;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Middleware\ThrottleRequestsWithRedis;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function () {
            Route::middleware('api')
                ->prefix('api/mobile/v1')
                ->group(base_path('routes/mobile_api.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->append(AssignRequestCorrelationId::class);

        $middleware->alias([
            'tenant' => IdentifyTenant::class,
            'tenant.access' => EnsureTenantAccess::class,
            'company.admin' => EnsureCompanyAdminAccess::class,
            'super.admin' => SuperAdminOnly::class,
            'plan.feature' => EnsurePlanFeatureAccess::class,
            'ip.whitelist' => EnforceCompanyIpWhitelist::class,
            'mobile.auth' => AuthenticateMobileToken::class,
        ]);

        // Ensure IdentifyTenant & tenant access checks ALWAYS run before SubstituteBindings
        $middleware->priority([
            HandlePrecognitiveRequests::class,
            AssignRequestCorrelationId::class,
            EncryptCookies::class,
            AddQueuedCookiesToResponse::class,
            StartSession::class,
            ShareErrorsFromSession::class,
            AuthenticateSession::class,
            ThrottleRequests::class,
            ThrottleRequestsWithRedis::class,
            Authenticate::class,
            IdentifyTenant::class,
            EnsureTenantAccess::class,
            EnsureCompanyAdminAccess::class,
            EnsurePlanFeatureAccess::class,
            SubstituteBindings::class,
            Authorize::class,
        ]);

        $middleware->web(append: [
            IdentifyTenant::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // Always return JSON for /api/* routes regardless of Accept header
        $exceptions->shouldRenderJsonWhen(function (Request $request, \Throwable $e) {
            return $request->is('api/*') || $request->expectsJson();
        });

        // Standardized JSON validation error response in Indonesian
        $exceptions->render(function (ValidationException $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Data yang dikirim belum valid. Mohon periksa kembali isian Anda.',
                    'errors' => $e->errors(),
                ], $e->status);
            }

            return null;
        });

        // Friendly Indonesian handling for expired CSRF token (419)
        $exceptions->render(function (TokenMismatchException $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Sesi keamanan telah kedaluwarsa. Silakan muat ulang dan coba kembali.',
                ], 419);
            }

            return back()
                ->withInput($request->except(['password', 'password_confirmation', '_token']))
                ->with('error', 'Sesi formulir Anda telah kedaluwarsa karena terlalu lama tidak aktif. Silakan coba kirim ulang.');
        });

        // Friendly Indonesian handling for Authentication errors on API
        $exceptions->render(function (AuthenticationException $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Autentikasi diperlukan. Silakan login atau sertakan API Key yang valid.',
                ], 401);
            }

            return null;
        });

        // Friendly Indonesian handling for Authorization errors on API
        $exceptions->render(function (AuthorizationException $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                $rawMessage = trim((string) $e->getMessage());
                $message = ($rawMessage === '' || strcasecmp($rawMessage, 'This action is unauthorized.') === 0)
                    ? 'Anda tidak memiliki izin untuk melakukan tindakan ini.'
                    : $rawMessage;

                return response()->json([
                    'success' => false,
                    'message' => $message,
                    'request_id' => $request->attributes->get('request_id'),
                ], 403);
            }

            return null;
        });

        // Friendly Indonesian handling for missing models / 404 routes on API
        $exceptions->render(function (ModelNotFoundException|NotFoundHttpException $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Data atau endpoint yang Anda cari tidak ditemukan.',
                    'request_id' => $request->attributes->get('request_id'),
                ], 404);
            }

            return null;
        });

        // Shield end users from raw SQL / database errors (log structured metadata without SQL PII)
        $exceptions->render(function (QueryException $e, Request $request) {
            $sqlState = (string) $e->getCode();
            $driverCode = (string) ($e->errorInfo[1] ?? '');
            $rawMessage = $e->getMessage();

            $isIntegrityConstraint = in_array($sqlState, ['23000', '23505', '23503', '23502', '23514', '22P02'], true)
                || $driverCode === '19'
                || str_contains($rawMessage, 'UNIQUE constraint')
                || str_contains($rawMessage, 'FOREIGN KEY constraint')
                || str_contains($rawMessage, 'NOT NULL constraint');

            $isUniqueConflict = in_array($sqlState, ['23505'], true)
                || str_contains($rawMessage, 'UNIQUE constraint')
                || str_contains($rawMessage, 'Duplicate entry');

            Log::error('Database QueryException intercepted', [
                'request_id' => $request->attributes->get('request_id'),
                'url' => $request->fullUrl(),
                'method' => $request->method(),
                'user_id' => $request->user()?->id,
                'connection' => $e->getConnectionName(),
                'sql_state' => $sqlState,
                'driver_code' => $driverCode,
                'is_integrity_error' => $isIntegrityConstraint,
            ]);

            if ($isIntegrityConstraint) {
                $status = $isUniqueConflict ? 409 : 422;
                $friendlyMessage = $isUniqueConflict
                    ? 'Data yang Anda kirimkan sudah terdaftar sebelumnya. Mohon periksa kembali agar tidak terjadi duplikasi.'
                    : 'Data tidak dapat diproses karena keterkaitan dengan data lain atau isian wajib yang belum sesuai. Mohon periksa kembali isian Anda.';
            } else {
                $status = 503;
                $friendlyMessage = 'Layanan basis data sedang mengalami gangguan sementara. Silakan coba kembali beberapa saat lagi.';
            }

            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => $friendlyMessage,
                    'request_id' => $request->attributes->get('request_id'),
                ], $status);
            }

            if (!config('app.debug')) {
                if (in_array($request->method(), ['GET', 'HEAD'], true)) {
                    return response()->view('errors.503', [], 503);
                }

                return back()
                    ->withInput($request->except(['password', 'password_confirmation', 'current_password', '_token']))
                    ->with('error', $friendlyMessage);
            }

            return null;
        });

        // Catch-all JSON error envelope for unexpected API exceptions
        $exceptions->render(function (\Throwable $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                $status = $e instanceof HttpExceptionInterface ? $e->getStatusCode() : 500;

                if ($status >= 500) {
                    Log::error('Unhandled API Exception', [
                        'request_id' => $request->attributes->get('request_id'),
                        'url' => $request->fullUrl(),
                        'method' => $request->method(),
                        'user_id' => $request->user()?->id,
                        'exception' => get_class($e),
                        'message' => $e->getMessage(),
                    ]);
                }

                $defaultClientMessages = [
                    400 => 'Permintaan tidak dapat diproses. Mohon periksa format data yang dikirim.',
                    401 => 'Autentikasi diperlukan. Silakan masuk kembali atau sertakan API Key yang valid.',
                    403 => 'Anda tidak memiliki izin untuk mengakses sumber daya ini.',
                    404 => 'Data atau endpoint yang Anda cari tidak ditemukan.',
                    405 => 'Metode permintaan HTTP tidak didukung pada endpoint ini.',
                    429 => 'Terlalu banyak permintaan dalam waktu singkat. Silakan tunggu beberapa saat lalu coba lagi.',
                ];

                $rawMessage = trim((string) $e->getMessage());
                $isGenericEnglish = $rawMessage === ''
                    || str_starts_with($rawMessage, 'The ')
                    || str_starts_with($rawMessage, 'Too Many Attempts')
                    || str_starts_with($rawMessage, 'This action is unauthorized');

                $message = $status >= 500
                    ? 'Terjadi gangguan sementara pada sistem. Silakan coba kembali beberapa saat lagi.'
                    : ($isGenericEnglish ? ($defaultClientMessages[$status] ?? 'Permintaan tidak dapat diproses.') : $rawMessage);

                return response()->json([
                    'success' => false,
                    'message' => $message,
                    'request_id' => $request->attributes->get('request_id'),
                ], $status);
            }

            return null;
        });
    })->create();

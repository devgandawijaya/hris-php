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
use App\Http\Middleware\IdentifyTenant;
use App\Http\Middleware\EnsureTenantAccess;
use App\Http\Middleware\EnsureCompanyAdminAccess;
use App\Http\Middleware\SuperAdminOnly;
use App\Http\Middleware\EnsurePlanFeatureAccess;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->alias([
            'tenant' => IdentifyTenant::class,
            'tenant.access' => EnsureTenantAccess::class,
            'company.admin' => EnsureCompanyAdminAccess::class,
            'super.admin' => SuperAdminOnly::class,
            'plan.feature' => EnsurePlanFeatureAccess::class,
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
                return response()->json([
                    'success' => false,
                    'message' => $e->getMessage() ?: 'Anda tidak memiliki izin untuk melakukan tindakan ini.',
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
                ], 404);
            }

            return null;
        });

        // Shield end users from raw SQL / database errors (log internally, show plain Indonesian)
        $exceptions->render(function (QueryException $e, Request $request) {
            Log::error('Database QueryException intercepted', [
                'url' => $request->fullUrl(),
                'method' => $request->method(),
                'user_id' => $request->user()?->id,
                'sql_state' => $e->getCode(),
                'message' => $e->getMessage(),
            ]);

            $friendlyMessage = 'Terjadi kendala saat menyimpan atau memproses data. Pastikan seluruh data sudah benar dan tidak duplikat atau masih digunakan data lain.';

            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => $friendlyMessage,
                ], 422);
            }

            if (!config('app.debug')) {
                return back()->withInput()->with('error', $friendlyMessage);
            }

            return null;
        });

        // Catch-all JSON error envelope for unexpected API exceptions
        $exceptions->render(function (\Throwable $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                $status = $e instanceof HttpExceptionInterface ? $e->getStatusCode() : 500;

                if ($status >= 500) {
                    Log::error('Unhandled API Exception', [
                        'url' => $request->fullUrl(),
                        'method' => $request->method(),
                        'exception' => get_class($e),
                        'message' => $e->getMessage(),
                    ]);
                }

                $message = ($status < 500 && $e->getMessage())
                    ? $e->getMessage()
                    : 'Terjadi gangguan sementara pada sistem. Silakan coba kembali beberapa saat lagi.';

                return response()->json([
                    'success' => false,
                    'message' => $message,
                ], $status);
            }

            return null;
        });
    })->create();

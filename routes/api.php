<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\V1\EmployeeApiController;
use App\Http\Controllers\Api\V1\AttendanceApiController;
use App\Http\Controllers\Api\V1\DepartmentApiController;
use App\Http\Controllers\Api\V1\LeaveApiController;
use App\Http\Controllers\Api\V1\PayrollApiController;
use App\Http\Controllers\Api\V1\WebhookApiController;
use App\Http\Controllers\Api\V1\OpenApiController;
use App\Http\Middleware\VerifyEnterpriseApiKey;

Route::get('/health', function () {
    return response()->json([
        'status' => 'ok',
        'app' => config('app.name'),
        'timestamp' => now()->toIso8601String(),
    ]);
});

Route::middleware(VerifyEnterpriseApiKey::class)->get('/user', function (Request $request) {
    $apiKey = $request->attributes->get('api_key');

    return response()->json([
        'success' => true,
        'data' => [
            'tenant_id' => $apiKey?->tenant_id,
            'tenant_name' => $apiKey?->tenant?->name,
            'api_key_name' => $apiKey?->name,
            'permissions' => $apiKey?->permissions ?? ['*'],
        ],
    ]);
});

// Phase 12: SaaS Midtrans Payment Gateway Webhook Notification
Route::post('/webhooks/midtrans', [App\Http\Controllers\Company\PaymentGatewayController::class, 'midtransWebhook'])->name('api.webhooks.midtrans');

// OpenAPI 3.1.0 Specification JSON Document (Public endpoint for Swagger/Postman/OpenAPI tools)
Route::get('/v1/openapi.json', [OpenApiController::class, 'spec'])->name('api.v1.openapi.json');

// Enterprise REST API v1 (Secured with X-API-KEY / Bearer Token + Granular Scopes + Rate Limiting)
Route::prefix('v1')->middleware('throttle:60,1')->group(function () {
    // 1. Employees (Master Data & Inbound Sync)
    Route::get('/employees', [EmployeeApiController::class, 'index'])
        ->middleware(VerifyEnterpriseApiKey::class . ':employees:read')
        ->name('api.v1.employees.index');
    Route::post('/employees', [EmployeeApiController::class, 'store'])
        ->middleware(VerifyEnterpriseApiKey::class . ':employees:write')
        ->name('api.v1.employees.store');
    Route::get('/employees/{id}', [EmployeeApiController::class, 'show'])
        ->middleware(VerifyEnterpriseApiKey::class . ':employees:read')
        ->name('api.v1.employees.show');
    Route::put('/employees/{id}', [EmployeeApiController::class, 'update'])
        ->middleware(VerifyEnterpriseApiKey::class . ':employees:write')
        ->name('api.v1.employees.update');

    // 2. Attendance & Biometric Devices
    Route::get('/attendance', [AttendanceApiController::class, 'index'])
        ->middleware(VerifyEnterpriseApiKey::class . ':attendance:read')
        ->name('api.v1.attendance.index');
    Route::post('/attendance', [AttendanceApiController::class, 'store'])
        ->middleware(VerifyEnterpriseApiKey::class . ':attendance:write')
        ->name('api.v1.attendance.store');
    Route::post('/attendance/bulk', [AttendanceApiController::class, 'bulkStore'])
        ->middleware(VerifyEnterpriseApiKey::class . ':attendance:write')
        ->name('api.v1.attendance.bulk');

    // 3. Departments & Organizational Units
    Route::get('/departments', [DepartmentApiController::class, 'index'])
        ->middleware(VerifyEnterpriseApiKey::class . ':departments:read')
        ->name('api.v1.departments.index');
    Route::post('/departments', [DepartmentApiController::class, 'store'])
        ->middleware(VerifyEnterpriseApiKey::class . ':departments:write')
        ->name('api.v1.departments.store');

    // 4. Leave & Time Off
    Route::get('/leave/types', [LeaveApiController::class, 'types'])
        ->middleware(VerifyEnterpriseApiKey::class . ':leave:read')
        ->name('api.v1.leave.types');
    Route::get('/leave/requests', [LeaveApiController::class, 'index'])
        ->middleware(VerifyEnterpriseApiKey::class . ':leave:read')
        ->name('api.v1.leave.requests.index');
    Route::post('/leave/requests', [LeaveApiController::class, 'store'])
        ->middleware(VerifyEnterpriseApiKey::class . ':leave:write')
        ->name('api.v1.leave.requests.store');

    // 5. Payroll & General Ledger Sync
    Route::get('/payroll/summary', [PayrollApiController::class, 'summary'])
        ->middleware(VerifyEnterpriseApiKey::class . ':payroll:read')
        ->name('api.v1.payroll.summary');

    // 6. Webhooks Catalog
    Route::get('/webhooks/events', [WebhookApiController::class, 'events'])
        ->middleware(VerifyEnterpriseApiKey::class)
        ->name('api.v1.webhooks.events');
});

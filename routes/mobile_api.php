<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\Mobile\V1\MobileAuthController;
use App\Http\Controllers\Api\Mobile\V1\MobileAttendanceController;
use App\Http\Controllers\Api\Mobile\V1\MobileEssController;
use App\Http\Controllers\Api\Mobile\V1\MobileOpenApiController;

/*
|--------------------------------------------------------------------------
| Giggs Mobile Apps API v1 (Prefix: /api/mobile/v1)
|--------------------------------------------------------------------------
| Dedicated REST API for Giggs Android & iOS Employee Self-Service (ESS)
| applications. Strictly separated from third-party Enterprise API (/api/v1).
*/

Route::get('/health', [MobileAuthController::class, 'health'])->name('api.mobile.v1.health');
Route::get('/openapi.json', [MobileOpenApiController::class, 'spec'])->name('api.mobile.v1.openapi.json');

// Public Mobile Auth
Route::prefix('auth')->middleware('throttle:15,1')->group(function () {
    Route::post('/login', [MobileAuthController::class, 'login'])->name('api.mobile.v1.auth.login');
    Route::post('/forgot-password', [MobileAuthController::class, 'forgotPassword'])->name('api.mobile.v1.auth.forgot-password');
});

// Authenticated Mobile ESS Endpoints (Bearer Token per Employee)
Route::middleware(['mobile.auth', 'throttle:120,1'])->group(function () {
    // 1. Auth & Profile
    Route::post('/auth/logout', [MobileAuthController::class, 'logout'])->name('api.mobile.v1.auth.logout');
    Route::post('/auth/device-token', [MobileAuthController::class, 'updateDeviceToken'])->name('api.mobile.v1.auth.device-token');
    Route::get('/me', [MobileAuthController::class, 'me'])->name('api.mobile.v1.me');
    Route::put('/me/profile', [MobileAuthController::class, 'updateProfile'])->name('api.mobile.v1.me.profile');

    // 2. Attendance (GPS Geofence + Selfie + QR Kiosk + Corrections)
    Route::prefix('attendance')->name('api.mobile.v1.attendance.')->group(function () {
        Route::get('/today', [MobileAttendanceController::class, 'today'])->name('today');
        Route::get('/history', [MobileAttendanceController::class, 'history'])->name('history');
        Route::post('/clock', [MobileAttendanceController::class, 'clock'])->name('clock');
        Route::post('/qr-scan', [MobileAttendanceController::class, 'qrScan'])->name('qr-scan');
        Route::get('/corrections', [MobileAttendanceController::class, 'corrections'])->name('corrections.index');
        Route::post('/corrections', [MobileAttendanceController::class, 'storeCorrection'])->name('corrections.store');
    });

    // 3. Leave (Cuti)
    Route::prefix('leave')->name('api.mobile.v1.leave.')->group(function () {
        Route::get('/balances', [MobileEssController::class, 'leaveBalances'])->name('balances');
        Route::get('/requests', [MobileEssController::class, 'leaveRequests'])->name('requests.index');
        Route::post('/requests', [MobileEssController::class, 'storeLeave'])->name('requests.store');
    });

    // 4. Overtime (Lembur)
    Route::get('/overtime', [MobileEssController::class, 'overtimes'])->name('api.mobile.v1.overtime.index');
    Route::post('/overtime', [MobileEssController::class, 'storeOvertime'])->name('api.mobile.v1.overtime.store');

    // 5. Reimbursements (Klaim & Struk)
    Route::get('/reimbursements', [MobileEssController::class, 'reimbursements'])->name('api.mobile.v1.reimbursements.index');
    Route::post('/reimbursements', [MobileEssController::class, 'storeReimbursement'])->name('api.mobile.v1.reimbursements.store');

    // 6. Digital Payslips (Slip Gaji)
    Route::get('/payslips', [MobileEssController::class, 'payslips'])->name('api.mobile.v1.payslips.index');
    Route::get('/payslips/{id}', [MobileEssController::class, 'showPayslip'])->name('api.mobile.v1.payslips.show');

    // 7. Announcements & Notifications
    Route::get('/announcements', [MobileEssController::class, 'announcements'])->name('api.mobile.v1.announcements.index');
    Route::get('/notifications', [MobileEssController::class, 'notifications'])->name('api.mobile.v1.notifications.index');
    Route::post('/notifications/{id}/read', [MobileEssController::class, 'markNotificationRead'])->name('api.mobile.v1.notifications.read');
    Route::post('/notifications/read-all', [MobileEssController::class, 'markAllNotificationsRead'])->name('api.mobile.v1.notifications.read-all');

    // 8. Manager Approvals (Supervisor / HR on Mobile)
    Route::prefix('approvals')->name('api.mobile.v1.approvals.')->group(function () {
        Route::get('/pending', [MobileEssController::class, 'pendingApprovals'])->name('pending');
        Route::post('/leave/{id}', [MobileEssController::class, 'decideLeave'])->name('leave.decide');
        Route::post('/overtime/{id}', [MobileEssController::class, 'decideOvertime'])->name('overtime.decide');
    });
});

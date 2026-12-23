<?php

namespace App\Http\Controllers\Api\Mobile\V1;

use App\Http\Controllers\Controller;
use App\Models\AttendanceRecord;
use App\Models\Employee;
use App\Models\LeaveBalance;
use App\Models\MobileAccessToken;
use App\Models\User;
use App\Tenancy\TenantManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class MobileAuthController extends Controller
{
    public function __construct(
        protected TenantManager $tenantManager
    ) {}

    public function health(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'service' => 'Giggs Mobile Apps API v1',
            'app' => config('app.name', 'Giggs'),
            'status' => 'ok',
            'timestamp' => now()->toIso8601String(),
        ]);
    }

    public function login(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => 'required|email',
            'password' => 'required|string',
            'device_name' => 'nullable|string|max:120',
            'device_platform' => 'nullable|in:android,ios,web',
            'fcm_token' => 'nullable|string|max:512',
            'tenant_slug' => 'nullable|string|max:100',
        ]);

        $user = User::where('email', $validated['email'])->first();
        if (!$user || !Hash::check($validated['password'], $user->password)) {
            return response()->json([
                'success' => false,
                'message' => 'Email atau kata sandi yang Anda masukkan tidak sesuai.',
            ], 401);
        }

        if ($user->is_active === false) {
            return response()->json([
                'success' => false,
                'message' => 'Akun Anda telah dinonaktifkan. Hubungi HR perusahaan.',
            ], 403);
        }

        // Resolve active tenant for mobile user
        $tenantQuery = $user->tenants();
        if (!empty($validated['tenant_slug'])) {
            $tenant = (clone $tenantQuery)->where('tenants.slug', $validated['tenant_slug'])->first();
        } else {
            $tenant = $user->active_tenant_id
                ? (clone $tenantQuery)->where('tenants.id', $user->active_tenant_id)->first()
                : $tenantQuery->first();
        }

        if (!$tenant) {
            return response()->json([
                'success' => false,
                'message' => 'Akun Anda belum terhubung dengan perusahaan aktif mana pun.',
            ], 403);
        }

        if (in_array($tenant->status, ['suspended', 'expired'], true)) {
            return response()->json([
                'success' => false,
                'message' => 'Akses perusahaan sedang ditangguhkan atau masa langganan telah berakhir.',
            ], 403);
        }

        $employee = Employee::withoutGlobalScopes()
            ->with(['department', 'position', 'company'])
            ->where('tenant_id', $tenant->id)
            ->where('user_id', $user->id)
            ->first();

        if ($employee && in_array($employee->status, ['terminated', 'resigned'], true) && !$user->hasManagementAccess($tenant->id)) {
            return response()->json([
                'success' => false,
                'message' => 'Akses aplikasi mobile ditutup karena status kepegawaian Anda telah berakhir.',
            ], 403);
        }

        $issued = MobileAccessToken::issue(
            $user,
            $tenant->id,
            $validated['device_name'] ?? 'Giggs Mobile App',
            $validated['device_platform'] ?? 'android',
            $validated['fcm_token'] ?? null
        );

        return response()->json([
            'success' => true,
            'message' => 'Login berhasil.',
            'data' => [
                'token_type' => 'Bearer',
                'access_token' => $issued['plain_text_token'],
                'expires_at' => $issued['token']->expires_at?->toIso8601String(),
                'user' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'phone' => $user->phone,
                    'has_management_access' => $user->hasManagementAccess($tenant->id),
                ],
                'tenant' => [
                    'id' => $tenant->id,
                    'name' => $tenant->name,
                    'slug' => $tenant->slug,
                ],
                'employee' => $employee ? [
                    'id' => $employee->id,
                    'employee_number' => $employee->employee_number,
                    'full_name' => $employee->full_name,
                    'department' => $employee->department?->name,
                    'position' => $employee->position?->title,
                    'employment_status' => $employee->employment_status,
                    'status' => $employee->status,
                ] : null,
            ],
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        /** @var MobileAccessToken|null $token */
        $token = $request->attributes->get('mobile_token');
        if ($token) {
            $token->update(['revoked_at' => now()]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Berhasil keluar dari sesi mobile.',
        ]);
    }

    public function updateDeviceToken(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'fcm_token' => 'required|string|max:512',
            'device_platform' => 'nullable|in:android,ios,web',
        ]);

        /** @var MobileAccessToken $token */
        $token = $request->attributes->get('mobile_token');
        $token->update([
            'fcm_token' => $validated['fcm_token'],
            'device_platform' => $validated['device_platform'] ?? $token->device_platform,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Device push notification token berhasil diperbarui.',
        ]);
    }

    public function forgotPassword(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => 'required|email',
        ]);

        $user = User::where('email', $validated['email'])->first();
        if ($user && $user->is_active !== false) {
            $token = Str::random(64);
            DB::table('password_reset_tokens')->updateOrInsert(
                ['email' => $user->email],
                ['token' => Hash::make($token), 'created_at' => now()]
            );

            $resetUrl = route('password.reset', ['token' => $token, 'email' => $user->email]);
            try {
                Mail::raw(
                    "Halo {$user->name},\n\nGunakan tautan berikut untuk mengatur ulang kata sandi akun Giggs Anda:\n{$resetUrl}\n\nTautan berlaku selama 60 menit.",
                    function ($message) use ($user) {
                        $message->to($user->email)->subject('Atur Ulang Kata Sandi - Giggs Mobile');
                    }
                );
            } catch (\Throwable $e) {
            }
        }

        return response()->json([
            'success' => true,
            'message' => 'Jika email terdaftar, tautan reset kata sandi telah dikirimkan.',
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        $user = $request->user();
        $tenant = $this->tenantManager->getTenant();
        /** @var Employee|null $employee */
        $employee = $request->attributes->get('mobile_employee');

        $todayAttendance = null;
        $leaveBalances = [];

        if ($employee) {
            $employee->load(['department', 'position', 'company.settings', 'reportsTo']);
            $todayAttendance = AttendanceRecord::where('tenant_id', $tenant->id)
                ->where('employee_id', $employee->id)
                ->where('date', now()->toDateString())
                ->first();

            $leaveBalances = LeaveBalance::with('leaveType')
                ->where('tenant_id', $tenant->id)
                ->where('employee_id', $employee->id)
                ->where('year', (int) now()->format('Y'))
                ->get()
                ->map(fn ($b) => [
                    'leave_type_id' => $b->leave_type_id,
                    'leave_type_name' => $b->leaveType?->name,
                    'total_allocated' => (int) $b->total_allocated,
                    'used' => (int) $b->used,
                    'remaining' => (int) $b->remaining,
                ])->values();
        }

        return response()->json([
            'success' => true,
            'data' => [
                'user' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'phone' => $user->phone,
                    'has_management_access' => $user->hasManagementAccess($tenant->id),
                ],
                'tenant' => [
                    'id' => $tenant->id,
                    'name' => $tenant->name,
                    'slug' => $tenant->slug,
                ],
                'employee' => $employee ? [
                    'id' => $employee->id,
                    'employee_number' => $employee->employee_number,
                    'full_name' => $employee->full_name,
                    'email' => $employee->email,
                    'phone' => $employee->phone,
                    'department' => $employee->department?->name,
                    'position' => $employee->position?->title,
                    'supervisor' => $employee->reportsTo?->full_name,
                    'employment_status' => $employee->employment_status,
                    'join_date' => $employee->join_date?->toDateString(),
                    'status' => $employee->status,
                ] : null,
                'today_attendance' => $todayAttendance,
                'leave_balances' => $leaveBalances,
            ],
        ]);
    }

    public function updateProfile(Request $request): JsonResponse
    {
        $user = $request->user();
        /** @var Employee|null $employee */
        $employee = $request->attributes->get('mobile_employee');

        $validated = $request->validate([
            'phone' => 'nullable|string|max:50',
            'current_password' => 'nullable|required_with:new_password|string',
            'new_password' => 'nullable|string|min:8|confirmed',
        ]);

        if (!empty($validated['new_password'])) {
            if (!Hash::check($validated['current_password'], $user->password)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Kata sandi saat ini tidak sesuai.',
                ], 422);
            }
            $user->password = Hash::make($validated['new_password']);
        }

        if (array_key_exists('phone', $validated)) {
            $user->phone = $validated['phone'];
            if ($employee) {
                $employee->update(['phone' => $validated['phone']]);
            }
        }
        $user->save();

        return response()->json([
            'success' => true,
            'message' => 'Profil akun mobile berhasil diperbarui.',
        ]);
    }
}

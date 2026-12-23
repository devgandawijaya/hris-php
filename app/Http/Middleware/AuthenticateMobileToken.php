<?php

namespace App\Http\Middleware;

use App\Models\Employee;
use App\Models\MobileAccessToken;
use App\Tenancy\TenantManager;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateMobileToken
{
    public function __construct(
        protected TenantManager $tenantManager
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $plainToken = $request->bearerToken();
        if (!$plainToken) {
            return response()->json([
                'success' => false,
                'message' => 'Token autentikasi Bearer wajib disertakan.',
                'request_id' => $request->attributes->get('request_id'),
            ], 401);
        }

        $tokenRecord = MobileAccessToken::with(['user', 'tenant'])
            ->where('token_hash', hash('sha256', $plainToken))
            ->first();

        if (!$tokenRecord || !$tokenRecord->isValid() || !$tokenRecord->user || !$tokenRecord->tenant) {
            return response()->json([
                'success' => false,
                'message' => 'Sesi mobile tidak valid atau telah kedaluwarsa. Silakan masuk kembali.',
                'request_id' => $request->attributes->get('request_id'),
            ], 401);
        }

        $user = $tokenRecord->user;
        $tenant = $tokenRecord->tenant;

        if ($user->is_active === false) {
            return response()->json([
                'success' => false,
                'message' => 'Akun Anda telah dinonaktifkan. Hubungi tim HR perusahaan.',
                'request_id' => $request->attributes->get('request_id'),
            ], 403);
        }

        if (in_array($tenant->status, ['suspended', 'expired'], true)) {
            return response()->json([
                'success' => false,
                'message' => 'Akses perusahaan sedang ditangguhkan atau masa langganan telah berakhir.',
                'request_id' => $request->attributes->get('request_id'),
            ], 403);
        }

        $this->tenantManager->setCurrentTenant($tenant);
        Auth::setUser($user);

        $employee = Employee::withoutGlobalScopes()
            ->where('tenant_id', $tenant->id)
            ->where('user_id', $user->id)
            ->first();

        if ($employee && in_array($employee->status, ['terminated', 'resigned'], true) && !$user->hasManagementAccess($tenant->id)) {
            return response()->json([
                'success' => false,
                'message' => 'Akses aplikasi mobile ditutup karena status kepegawaian Anda telah berakhir.',
                'request_id' => $request->attributes->get('request_id'),
            ], 403);
        }

        $tokenRecord->forceFill(['last_used_at' => now()])->saveQuietly();
        $request->attributes->set('mobile_token', $tokenRecord);
        $request->attributes->set('mobile_employee', $employee);

        return $next($request);
    }
}

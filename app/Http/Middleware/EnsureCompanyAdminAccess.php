<?php

namespace App\Http\Middleware;

use App\Tenancy\TenantManager;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureCompanyAdminAccess
{
    public const MANAGEMENT_ROLES = [
        'super-admin',
        'saas-admin',
        'company-owner',
        'company-admin',
        'hr-director',
        'hr-manager',
        'hr_manager',
        'hr-staff',
        'payroll-staff',
        'finance',
        'department-head',
        'manager',
        'team-leader',
        'auditor',
    ];

    public function __construct(protected TenantManager $tenantManager) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::user();

        if (!$user) {
            return redirect()->route('login');
        }

        if ($user->is_super_admin) {
            return $next($request);
        }

        $tenantId = $this->tenantManager->getActiveTenantId() ?? $user->active_tenant_id;

        $isTenantOwner = $tenantId && $user->tenants()
            ->where('tenants.id', $tenantId)
            ->wherePivot('is_owner', true)
            ->exists();

        if ($isTenantOwner || $user->hasRole(self::MANAGEMENT_ROLES)) {
            return $next($request);
        }

        if ($request->expectsJson()) {
            return response()->json([
                'success' => false,
                'message' => 'Anda tidak memiliki hak akses ke modul administrasi perusahaan.',
            ], 403);
        }

        return redirect()->route('ess.dashboard')
            ->with('error', 'Anda tidak memiliki hak akses ke halaman administrasi HR. Anda dialihkan ke Portal Mandiri Karyawan (ESS).');
    }
}

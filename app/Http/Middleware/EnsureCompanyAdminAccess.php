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

    public const WRITE_ADMIN_ROLES = [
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
    ];

    /**
     * Route prefixes that are strictly restricted from operational team-leader role.
     */
    public const TEAM_LEADER_RESTRICTED_PREFIXES = [
        'payroll',
        'salary-components',
        'thr',
        'thr-disbursements',
        'tax-reconciliation',
        'ebupot',
        'disbursal',
        'billing',
        'payment-gateway',
        'integrations',
        'security',
        'zero-trust',
        'disaster-recovery',
        'pdp',
        'terminations',
        'vss',
        'esop',
        'cron',
        'workflows',
        'wage-scales',
    ];

    public function __construct(protected TenantManager $tenantManager) {}

    public function handle(Request $request, Closure $next, ?string $permission = null): Response
    {
        $user = Auth::user();

        if (!$user) {
            return redirect()->route('login');
        }

        if ($user->is_super_admin || session('impersonator_super_admin_id')) {
            return $next($request);
        }

        $tenantId = $this->tenantManager->getActiveTenantId() ?? $user->active_tenant_id;

        $isTenantOwner = $tenantId && $user->tenants()
            ->where('tenants.id', $tenantId)
            ->wherePivot('is_owner', true)
            ->exists();

        if (!$isTenantOwner && !$user->hasRole(self::MANAGEMENT_ROLES, $tenantId)) {
            if ($request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Anda tidak memiliki hak akses ke modul administrasi perusahaan.',
                ], 403);
            }

            return redirect()->route('ess.dashboard')
                ->with('error', 'Anda tidak memiliki hak akses ke halaman administrasi HR. Anda dialihkan ke Portal Mandiri Karyawan (ESS).');
        }

        // Enforce read-only policy for users whose highest tenant role is auditor
        $roleSlugs = $user->scopedRoles($tenantId)->pluck('slug')->all();
        $hasWriteRole = $isTenantOwner || !empty(array_intersect($roleSlugs, self::WRITE_ADMIN_ROLES));
        $isReadOnlyAuditor = !$hasWriteRole && in_array('auditor', $roleSlugs, true) && !in_array('team-leader', $roleSlugs, true);

        if ($isReadOnlyAuditor && !in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true)) {
            $message = 'Peran Auditor hanya memiliki akses baca (read-only) dan tidak dapat mengubah atau menghapus data.';
            if ($request->expectsJson()) {
                return response()->json(['success' => false, 'message' => $message], 403);
            }

            abort(403, $message);
        }

        // Restrict team-leader from high-privilege financial, security, billing, and termination modules
        $isTeamLeaderOnly = !$hasWriteRole && in_array('team-leader', $roleSlugs, true);
        if ($isTeamLeaderOnly) {
            $firstSegment = explode('/', ltrim($request->path(), '/'))[0] ?? '';
            if (in_array($firstSegment, self::TEAM_LEADER_RESTRICTED_PREFIXES, true)) {
                $message = 'Peran Team Leader tidak memiliki izin untuk mengakses modul administratif atau finansial ini.';
                if ($request->expectsJson()) {
                    return response()->json(['success' => false, 'message' => $message], 403);
                }

                abort(403, $message);
            }
        }

        // Optional granular permission enforcement hook (e.g. middleware('company.admin:payroll.manage'))
        if ($permission !== null && !$isTenantOwner && !$user->hasPermission($permission, $tenantId)) {
            $message = 'Akun Anda belum memiliki izin khusus yang diperlukan untuk melakukan tindakan ini.';
            if ($request->expectsJson()) {
                return response()->json(['success' => false, 'message' => $message], 403);
            }

            abort(403, $message);
        }

        return $next($request);
    }
}

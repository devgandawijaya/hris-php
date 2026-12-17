<?php

namespace App\Http\Middleware;

use App\Services\Security\AuditService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use App\Tenancy\TenantManager;
use Illuminate\Support\Facades\Auth;

class EnsureTenantAccess
{
    public function __construct(
        protected TenantManager $tenantManager,
        protected AuditService $auditService
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::user();

        if (!$this->tenantManager->hasActiveTenant()) {
            if ($user && $user->is_super_admin) {
                return redirect()->route('super.admin.dashboard')
                    ->with('warning', 'Silakan pilih perusahaan terlebih dahulu melalui menu Impersonasi untuk mengakses ruang kerja tenant.');
            }

            if ($user) {
                Auth::logout();
                if ($request->hasSession()) {
                    $request->session()->invalidate();
                    $request->session()->regenerateToken();
                }
            }

            return redirect()->route('login')->with('error', 'Akun Anda belum terhubung dengan perusahaan aktif. Silakan login kembali atau hubungi administrator.');
        }

        $tenant = $this->tenantManager->getTenant();

        // Super Admin bypasses tenant membership & IP whitelist check
        if ($user && $user->is_super_admin) {
            return $next($request);
        }

        // Validate user belongs to this tenant
        if ($user && !$user->tenants()->where('tenants.id', $tenant->id)->exists()) {
            abort(403, 'Anda tidak memiliki hak akses ke entitas perusahaan ini.');
        }

        // Validate corporate IP whitelist policy (when active rules exist)
        if (!$this->auditService->isIpAllowed($tenant->id, $request->ip() ?? '127.0.0.1')) {
            abort(403, 'Akses dari alamat IP Anda tidak diizinkan oleh kebijakan keamanan perusahaan.');
        }

        // Validate tenant status
        if ($tenant->status === 'suspended') {
            abort(403, 'Akses perusahaan ini sedang ditangguhkan. Silakan hubungi Administrator.');
        }

        if (
            $tenant->status === 'expired'
            && !$request->routeIs('company.billing.*')
            && !$request->routeIs('company.payment-gateway.*')
        ) {
            return redirect()->route('company.billing.index')->with('warning', 'Masa aktif langganan perusahaan telah berakhir. Silakan lakukan perpanjangan.');
        }

        return $next($request);
    }
}


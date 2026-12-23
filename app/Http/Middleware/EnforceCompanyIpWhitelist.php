<?php

namespace App\Http\Middleware;

use App\Models\CompanyIpWhitelist;
use App\Tenancy\TenantManager;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnforceCompanyIpWhitelist
{
    public function __construct(protected TenantManager $tenantManager) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::user();
        if (!$user || $user->is_super_admin || session('impersonator_super_admin_id')) {
            return $next($request);
        }

        $tenantId = $this->tenantManager->getActiveTenantId() ?? $user->active_tenant_id;
        if (!$tenantId) {
            return $next($request);
        }

        $allowedIps = CompanyIpWhitelist::where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->pluck('ip_address')
            ->all();

        // Only enforce when the company has explicitly configured at least one active IP rule
        if (empty($allowedIps)) {
            return $next($request);
        }

        $clientIp = (string) $request->ip();
        // In local/testing environments, allow loopback and private Docker bridge IPs (e.g. 172.x.x.x, 10.x.x.x, 192.168.x.x)
        $isPrivateOrLoopback = filter_var(
            $clientIp,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
        ) === false;
        if (app()->environment('local', 'testing') && $isPrivateOrLoopback) {
            return $next($request);
        }

        // Prevent permanent self-lockout: tenant owners can always reach security settings to manage IP whitelist
        if ($request->is('security*') && $user->tenants()->where('tenants.id', $tenantId)->wherePivot('is_owner', true)->exists()) {
            return $next($request);
        }

        if (in_array($clientIp, $allowedIps, true) || in_array('*', $allowedIps, true)) {
            return $next($request);
        }

        $message = "Akses ditolak: Alamat IP Anda ({$clientIp}) tidak terdaftar dalam Daftar Putih IP (IP Whitelist) perusahaan.";
        if ($request->expectsJson()) {
            return response()->json(['success' => false, 'message' => $message], 403);
        }

        abort(403, $message);
    }
}

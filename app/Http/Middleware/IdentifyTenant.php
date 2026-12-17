<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use App\Tenancy\TenantManager;
use App\Models\Tenant;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\View;

class IdentifyTenant
{
    public function __construct(protected TenantManager $tenantManager) {}

    public function handle(Request $request, Closure $next): Response
    {
        $tenantId = null;
        $user = Auth::user();

        // Never bind a tenant context when a Super Admin browses platform routes outside impersonation
        $isSuperAdminPlatformRoute = $user
            && $user->is_super_admin
            && !$request->session()->has('impersonator_super_admin_id')
            && $request->is('super-admin*');

        if ($isSuperAdminPlatformRoute) {
            $this->tenantManager->setCurrentTenant(null);
            Log::shareContext(['user_id' => $user->id, 'tenant_id' => null]);

            return $next($request);
        }

        // 1. Resolve by session (only trusted server-side state, never untrusted X-Tenant-ID header on web)
        if ($request->hasSession() && $request->session()->has('active_tenant_id')) {
            $sessionTenantId = (int) $request->session()->get('active_tenant_id');

            // Verify authenticated non-super-admin user still belongs to this session tenant
            if (
                !$user
                || $user->is_super_admin
                || $request->session()->has('impersonator_super_admin_id')
                || $user->tenants()->where('tenants.id', $sessionTenantId)->exists()
            ) {
                $tenantId = $sessionTenantId;
            } else {
                $request->session()->forget('active_tenant_id');
            }
        }

        // 2. Fallback to authenticated user's active tenant or first accessible tenant
        if (!$tenantId && $user) {
            if ($user->active_tenant_id) {
                $tenantId = (int) $user->active_tenant_id;
            } else {
                $tenantUser = $user->tenants()->first();
                $tenantId = $tenantUser?->id;
            }
        }

        if ($tenantId) {
            $tenant = Tenant::find($tenantId);
            if ($tenant) {
                $this->tenantManager->setCurrentTenant($tenant);

                // Synchronize server-resolved tenant into session for authenticated users
                if ($user && $request->hasSession() && (int) $request->session()->get('active_tenant_id') !== (int) $tenant->id) {
                    $request->session()->put('active_tenant_id', $tenant->id);
                }

                Log::shareContext([
                    'tenant_id' => $tenant->id,
                    'user_id' => $user?->id,
                ]);

                // Share globally with Blade views
                View::share('currentTenant', $tenant);
                View::share('currentCompany', $this->tenantManager->getCompany());
            }
        } elseif ($user) {
            Log::shareContext(['user_id' => $user->id]);
        }

        return $next($request);
    }
}


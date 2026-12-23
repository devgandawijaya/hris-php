<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use App\Services\Subscription\PlanGatingService;
use App\Models\Tenant;
use App\Tenancy\TenantManager;

class EnsurePlanFeatureAccess
{
    public function __construct(
        protected PlanGatingService $planGatingService,
        protected TenantManager $tenantManager
    ) {}

    public function handle(Request $request, Closure $next, string $featureKey): Response
    {
        $tenant = $this->tenantManager->getTenant();
        if (!$tenant) {
            $tenantId = session('active_tenant_id') ?? $request->user()?->active_tenant_id;
            $tenant = $tenantId ? Tenant::find($tenantId) : null;
        }

        if (!$tenant) {
            if ($request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Ruang kerja perusahaan aktif tidak ditemukan. Silakan masuk kembali.',
                ], 403);
            }

            abort(403, 'Ruang kerja perusahaan aktif tidak ditemukan. Silakan masuk kembali.');
        }

        if ($request->user()?->is_super_admin || session('impersonator_super_admin_id')) {
            return $next($request);
        }

        // Allow full evaluation during active 14-day free trial or when no subscription plan is attached
        $plan = $this->planGatingService->getPlan($tenant);
        if ($plan === null || $tenant->status === 'trial' || $tenant->activeSubscription?->status === 'trial') {
            return $next($request);
        }

        if (!$this->planGatingService->hasFeature($tenant, $featureKey)) {
            if ($request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Akses ditolak: Fitur ini tidak termasuk dalam paket langganan aktif Anda. Silakan lakukan upgrade paket.',
                    'upgrade_required' => true,
                ], 403);
            }

            return redirect()->route('company.billing.index')->with(
                'error',
                'Fitur ini memerlukan paket langganan yang lebih tinggi. Silakan lakukan upgrade paket untuk membuka akses.'
            );
        }

        return $next($request);
    }
}

<?php

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Tenant;
use App\Services\SuperAdmin\ImpersonationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Log;

class ImpersonationController extends Controller
{
    public function __construct(
        protected ImpersonationService $impersonationService
    ) {}

    public function start(Request $request, int $tenantId): RedirectResponse
    {
        $tenant = Tenant::findOrFail($tenantId);
        $superAdmin = $request->user();

        try {
            $impersonatedUser = $this->impersonationService->impersonateTenant($tenant, $superAdmin);
            return redirect()->route('company.dashboard')->with(
                'warning',
                "Mode Impersonasi Aktif: Anda masuk sebagai {$impersonatedUser->name} pada perusahaan {$tenant->name}."
            );
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        } catch (\Throwable $e) {
            Log::error('Impersonation failed', [
                'tenant_id' => $tenantId,
                'super_admin_id' => $superAdmin?->id,
                'error' => $e->getMessage(),
            ]);
            return back()->with('error', 'Gagal memulai sesi impersonasi karena gangguan sistem. Silakan coba kembali beberapa saat lagi.');
        }
    }

    public function leave(Request $request): RedirectResponse
    {
        $tenantId = session('impersonated_tenant_id');
        $superAdmin = $this->impersonationService->leaveImpersonation();

        if ($superAdmin) {
            $redirect = $tenantId
                ? route('super.admin.companies.show', $tenantId)
                : route('super.admin.dashboard');

            return redirect($redirect)->with('success', 'Sesi impersonasi selesai. Anda telah kembali ke Portal Super Admin.');
        }

        $user = $request->user();
        if ($user && $user->is_super_admin) {
            return redirect()->route('super.admin.dashboard');
        }

        return redirect()->route($user && $user->hasManagementAccess() ? 'company.dashboard' : 'ess.dashboard')
            ->with('info', 'Tidak ada sesi impersonasi yang sedang aktif.');
    }
}

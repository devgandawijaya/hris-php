<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Tenant;
use Illuminate\Support\Facades\Auth;
use Illuminate\Http\RedirectResponse;

class TenantSwitchController extends Controller
{
    public function switch(Request $request, int $tenantId): RedirectResponse
    {
        $user = Auth::user();

        if (!$user->is_super_admin && !$user->tenants()->where('tenants.id', $tenantId)->exists()) {
            abort(403, 'Anda tidak terdaftar dalam entitas perusahaan yang dipilih.');
        }

        $tenant = Tenant::findOrFail($tenantId);

        if (!$user->is_super_admin && $tenant->status === 'suspended') {
            return back()->with('error', "Tidak dapat beralih ke perusahaan {$tenant->name} karena akses perusahaan tersebut sedang ditangguhkan.");
        }

        $user->update(['active_tenant_id' => $tenant->id]);
        $request->session()->put('active_tenant_id', $tenant->id);

        $targetRoute = $user->hasManagementAccess($tenant->id)
            ? 'company.dashboard'
            : 'ess.dashboard';

        return redirect()->route($targetRoute)->with('success', "Berhasil beralih ke ruang kerja perusahaan: {$tenant->name}");
    }
}


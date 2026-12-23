<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Tenant;
use App\Models\AuditLog;
use App\Models\Subscription;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Illuminate\Http\RedirectResponse;

class CompanyManagementController extends Controller
{
    public function index(Request $request): View
    {
        $query = Tenant::with([
            'companies' => fn ($q) => $q->withoutGlobalScopes(),
            'activeSubscription' => fn ($q) => $q->withoutGlobalScopes()->with('plan'),
        ])->withCount([
            'companies' => fn ($q) => $q->withoutGlobalScopes(),
            'users',
        ]);

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('slug', 'like', "%{$search}%");
            });
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        $tenants = $query->latest()->paginate(10)->withQueryString();

        return view('super-admin.companies.index', compact('tenants'));
    }

    public function show(int $id): View
    {
        $tenant = Tenant::with([
            'companies' => fn ($q) => $q->withoutGlobalScopes()->with(['settings' => fn ($sq) => $sq->withoutGlobalScopes()]),
            'users',
            'activeSubscription' => fn ($q) => $q->withoutGlobalScopes()->with('plan'),
        ])->findOrFail($id);

        return view('super-admin.companies.show', compact('tenant'));
    }

    public function toggleStatus(Request $request, int $id): RedirectResponse
    {
        $tenant = Tenant::findOrFail($id);
        $oldStatus = $tenant->status;
        $newStatus = in_array($oldStatus, ['active', 'trial'], true) ? 'suspended' : 'active';

        DB::transaction(function () use ($tenant, $oldStatus, $newStatus, $request) {
            $tenant->update(['status' => $newStatus]);

            AuditLog::withoutGlobalScopes()->create([
                'tenant_id' => $tenant->id,
                'user_id' => Auth::id(),
                'action' => 'tenant.status_change',
                'auditable_type' => Tenant::class,
                'auditable_id' => $tenant->id,
                'old_values' => ['status' => $oldStatus],
                'new_values' => ['status' => $newStatus],
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
        });

        $statusLabel = $newStatus === 'active' ? 'Aktif' : 'Ditangguhkan';

        return back()->with('success', "Status perusahaan {$tenant->name} berhasil diubah menjadi {$statusLabel}.");
    }

    public function updatePlan(Request $request, int $id): RedirectResponse
    {
        $tenant = Tenant::findOrFail($id);

        $validated = $request->validate([
            'plan_id' => ['required', 'exists:subscription_plans,id'],
            'billing_cycle' => ['required', 'in:monthly,yearly'],
        ]);

        DB::transaction(function () use ($tenant, $validated, $request) {
            $sub = $tenant->activeSubscription()->withoutGlobalScopes()->first();
            if ($sub) {
                $sub->update([
                    'plan_id' => $validated['plan_id'],
                    'billing_cycle' => $validated['billing_cycle'],
                    'status' => 'active',
                ]);
            } else {
                Subscription::withoutGlobalScopes()->create([
                    'tenant_id' => $tenant->id,
                    'plan_id' => $validated['plan_id'],
                    'status' => 'active',
                    'billing_cycle' => $validated['billing_cycle'],
                    'starts_at' => now(),
                ]);
            }

            if ($tenant->status === 'expired') {
                $tenant->update(['status' => 'active']);
            }

            AuditLog::withoutGlobalScopes()->create([
                'tenant_id' => $tenant->id,
                'user_id' => Auth::id(),
                'action' => 'tenant.plan_change',
                'auditable_type' => Tenant::class,
                'auditable_id' => $tenant->id,
                'new_values' => $validated,
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
        });

        return back()->with('success', "Paket langganan perusahaan {$tenant->name} berhasil diperbarui.");
    }
}


<?php

namespace App\Http\Controllers\Company;

use App\Http\Controllers\Controller;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPlan;
use App\Services\Billing\SubscriptionBillingService;
use App\Services\Security\AuditService;
use App\Tenancy\TenantManager;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class BillingController extends Controller
{
    public function __construct(
        protected TenantManager $tenantManager,
        protected SubscriptionBillingService $billingService,
        protected AuditService $auditService
    ) {}

    public function index(): View
    {
        $tenant = $this->tenantManager->getTenant();
        $usage = $this->billingService->getSubscriptionUsage($tenant);

        $plans = SubscriptionPlan::where('is_active', true)->get();

        $invoices = SubscriptionInvoice::where('tenant_id', $tenant->id)
            ->latest()
            ->paginate(10);

        return view('company.billing.index', compact('usage', 'plans', 'invoices'));
    }

    public function changePlan(Request $request): RedirectResponse
    {
        $tenant = $this->tenantManager->getTenant();
        $sub = $tenant->subscription;

        if (!$sub) {
            return back()->with('error', 'Langganan aktif tidak ditemukan.');
        }

        $validated = $request->validate([
            'plan_id' => 'required|exists:subscription_plans,id',
            'billing_cycle' => 'required|in:monthly,yearly',
        ]);

        $newPlan = SubscriptionPlan::findOrFail($validated['plan_id']);
        $invoice = $this->billingService->changePlan($sub, $newPlan, $validated['billing_cycle']);

        $this->auditService->log(
            $tenant->id,
            $request->user()?->id,
            'subscription_plan_change_requested',
            SubscriptionInvoice::class,
            $invoice->id,
            ['current_plan_id' => $sub->plan_id, 'current_billing_cycle' => $sub->billing_cycle],
            ['target_plan_id' => $newPlan->id, 'target_billing_cycle' => $validated['billing_cycle'], 'invoice_number' => $invoice->invoice_number]
        );

        return redirect()->route('company.payment-gateway.checkout', $invoice->id)
            ->with('success', "Tagihan perubahan paket ke {$newPlan->name} ({$invoice->invoice_number}) berhasil diterbitkan. Paket akan otomatis aktif setelah pembayaran terkonfirmasi.");
    }

    public function payInvoice(Request $request, SubscriptionInvoice $invoice): RedirectResponse
    {
        $user = $request->user();

        // Prevent tenant self-marking invoices as paid without verified payment gateway settlement
        if (!$user || !$user->is_super_admin) {
            return redirect()->route('company.payment-gateway.checkout', $invoice->id)
                ->with('info', 'Konfirmasi pembayaran dilakukan melalui Payment Gateway. Silakan selesaikan pembayaran pada halaman checkout berikut.');
        }

        $validated = $request->validate([
            'payment_method' => 'required|string|in:bank_transfer,virtual_account,credit_card,qris',
        ]);

        if ($invoice->status === 'paid') {
            return back()->with('info', "Tagihan {$invoice->invoice_number} sudah berstatus lunas sebelumnya.");
        }

        $this->billingService->markInvoicePaid($invoice, $validated['payment_method']);

        $this->auditService->log(
            $invoice->tenant_id,
            $user->id,
            'subscription_invoice_paid_manual',
            SubscriptionInvoice::class,
            $invoice->id,
            ['status' => 'pending'],
            ['status' => 'paid', 'payment_method' => $validated['payment_method'], 'invoice_number' => $invoice->invoice_number]
        );

        return back()->with('success', "Pembayaran tagihan {$invoice->invoice_number} berhasil dikonfirmasi. Layanan paket aktif.");
    }
}


<?php

namespace App\Http\Controllers\Company;

use App\Http\Controllers\Controller;
use App\Models\PaymentGatewayTransaction;
use App\Models\SubscriptionInvoice;
use App\Services\Payment\PaymentGatewayService;
use App\Tenancy\TenantManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class PaymentGatewayController extends Controller
{
    public function __construct(
        protected TenantManager $tenantManager,
        protected PaymentGatewayService $gatewayService
    ) {}

    public function checkout(Request $request, SubscriptionInvoice $invoice): View|RedirectResponse
    {
        if ($invoice->status === 'paid') {
            return redirect()->route('company.billing.index')
                ->with('info', "Tagihan {$invoice->invoice_number} sudah berstatus lunas.");
        }

        $validated = $request->validate([
            'payment_type' => ['nullable', 'string', 'in:qris,bca_va,mandiri_va,bni_va,credit_card'],
        ]);

        $tenant = $this->tenantManager->getTenant();
        $company = app(\App\Tenancy\TenantManager::class)->requireCompany($tenant->id);

        $paymentType = $validated['payment_type'] ?? 'qris';
        $transaction = $this->gatewayService->createCheckoutTransaction($invoice, 'midtrans', $paymentType);

        $plan = $invoice->subscription?->plan ?? null;
        $snapToken = $transaction->snap_token;
        $clientKey = config('services.midtrans.client_key', 'SB-Mid-client-demo123456');
        $isConfigured = !empty(config('services.midtrans.server_key'));

        return view('company.billing.checkout', compact('company', 'invoice', 'plan', 'snapToken', 'transaction', 'isConfigured', 'clientKey'));
    }

    public function simulateSuccess(Request $request, PaymentGatewayTransaction $transaction): RedirectResponse
    {
        if (app()->isProduction()) {
            abort(403, 'Simulasi pembayaran tidak diperbolehkan pada lingkungan produksi.');
        }

        $tenant = $this->tenantManager->getTenant();
        if ($tenant && $transaction->tenant_id !== $tenant->id) {
            abort(403, 'Anda tidak memiliki akses ke transaksi pembayaran ini.');
        }

        $this->gatewayService->simulateSandboxPayment($transaction);

        return redirect()->route('company.billing.index')
            ->with('success', "Pembayaran simulasi berhasil diverifikasi! Paket langganan SaaS Anda telah aktif dan diperpanjang.");
    }

    public function midtransWebhook(Request $request): JsonResponse
    {
        $payload = $request->all();
        $serverKey = config('services.midtrans.server_key');

        if (empty($serverKey)) {
            return response()->json([
                'status' => 'misconfigured',
                'message' => 'Midtrans server key is not configured.',
            ], 500);
        }

        $transaction = $this->gatewayService->handleMidtransWebhook($payload, $serverKey);

        if (!$transaction) {
            return response()->json(['status' => 'ignored'], 200);
        }

        return response()->json(['status' => 'success', 'order_id' => $transaction->order_id], 200);
    }
}

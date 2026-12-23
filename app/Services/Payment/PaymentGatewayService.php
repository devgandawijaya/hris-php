<?php

namespace App\Services\Payment;

use App\Models\PaymentGatewayTransaction;
use App\Models\SubscriptionInvoice;
use App\Services\Billing\SubscriptionBillingService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

class PaymentGatewayService
{
    public function __construct(
        protected SubscriptionBillingService $billingService
    ) {}

    /**
     * Create a payment gateway transaction and snap token.
     */
    public function createCheckoutTransaction(
        SubscriptionInvoice $invoice,
        string $gateway = 'midtrans',
        string $paymentType = 'qris'
    ): PaymentGatewayTransaction {
        if ($invoice->status === 'paid') {
            throw new InvalidArgumentException('Tagihan ini sudah berstatus lunas sehingga tidak perlu dibayar kembali.');
        }

        // Reuse existing pending transaction for the same invoice & payment type to prevent duplicate rows on page refresh
        $existingPending = PaymentGatewayTransaction::where('subscription_invoice_id', $invoice->id)
            ->where('gateway_provider', $gateway)
            ->where('payment_type', $paymentType)
            ->where('transaction_status', 'pending')
            ->latest()
            ->first();

        if ($existingPending) {
            return $existingPending;
        }

        $orderId = 'ORDER-' . $invoice->invoice_number . '-' . time() . '-' . strtoupper(bin2hex(random_bytes(2)));
        $grossAmount = (float) ($invoice->total_amount > 0 ? $invoice->total_amount : $invoice->amount);

        // Call real Midtrans Snap API when server_key is configured outside testing; otherwise use sandbox simulation
        $snapToken = 'SNAP-' . strtoupper(bin2hex(random_bytes(16)));
        $isProdMidtrans = (bool) config('services.midtrans.is_production', false);
        $snapBase = $isProdMidtrans ? 'https://app.midtrans.com' : 'https://app.sandbox.midtrans.com';
        $paymentUrl = "{$snapBase}/snap/v2/vtweb/{$snapToken}";

        $serverKey = config('services.midtrans.server_key');
        if ($gateway === 'midtrans' && !empty($serverKey) && !app()->environment('testing')) {
            try {
                $response = \Illuminate\Support\Facades\Http::timeout(10)
                    ->withBasicAuth($serverKey, '')
                    ->acceptJson()
                    ->post("{$snapBase}/snap/v1/transactions", [
                        'transaction_details' => [
                            'order_id' => $orderId,
                            'gross_amount' => (int) round($grossAmount),
                        ],
                        'item_details' => [
                            [
                                'id' => $invoice->invoice_number,
                                'price' => (int) round($grossAmount),
                                'quantity' => 1,
                                'name' => 'Giggs SaaS Subscription - ' . ($invoice->subscription?->plan?->name ?? 'Enterprise Plan'),
                            ],
                        ],
                    ]);
                if ($response->successful() && $response->json('token')) {
                    $snapToken = (string) $response->json('token');
                    $paymentUrl = (string) ($response->json('redirect_url') ?: "{$snapBase}/snap/v2/vtweb/{$snapToken}");
                }
            } catch (\Throwable $e) {
                Log::warning('Midtrans Snap API request failed; falling back to local sandbox token', [
                    'order_id' => $orderId,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $transaction = PaymentGatewayTransaction::create([
            'tenant_id' => $invoice->tenant_id,
            'subscription_invoice_id' => $invoice->id,
            'gateway_provider' => $gateway,
            'order_id' => $orderId,
            'gross_amount' => $grossAmount,
            'payment_type' => $paymentType,
            'transaction_status' => 'pending',
            'snap_token' => $snapToken,
            'payment_url' => $paymentUrl,
            'raw_payload' => [
                'item_details' => [
                    [
                        'id' => $invoice->invoice_number,
                        'price' => $grossAmount,
                        'quantity' => 1,
                        'name' => 'Giggs SaaS Subscription - ' . ($invoice->subscription?->plan?->name ?? 'Enterprise Plan'),
                    ]
                ],
            ],
        ]);

        return $transaction;
    }

    /**
     * Handle Midtrans HTTP notification webhook with fail-closed SHA512 signature verification & strict idempotency.
     */
    public function handleMidtransWebhook(array $payload, ?string $serverKey = null): ?PaymentGatewayTransaction
    {
        $orderId = $payload['order_id'] ?? null;
        $statusCode = $payload['status_code'] ?? null;
        $grossAmount = $payload['gross_amount'] ?? null;
        $transactionStatus = $payload['transaction_status'] ?? null;
        $fraudStatus = $payload['fraud_status'] ?? null;
        $signatureKey = $payload['signature_key'] ?? null;

        // Fail-closed: reject all webhooks when Midtrans server key is not configured
        if (empty($serverKey)) {
            Log::error('Midtrans Webhook rejected: server key is not configured.', [
                'order_id' => $orderId,
            ]);
            return null;
        }

        if (!$orderId || !$statusCode || $grossAmount === null || empty($signatureKey)) {
            Log::warning('Midtrans Webhook rejected: missing required signature fields.', [
                'order_id' => $orderId,
            ]);
            return null;
        }

        $expectedSignature = hash('sha512', $orderId . $statusCode . $grossAmount . $serverKey);
        if (!hash_equals($expectedSignature, (string) $signatureKey)) {
            Log::warning('Midtrans Webhook rejected: invalid SHA512 signature.', [
                'order_id' => $orderId,
            ]);
            return null;
        }

        return DB::transaction(function () use ($orderId, $grossAmount, $transactionStatus, $fraudStatus, $payload) {
            /** @var PaymentGatewayTransaction|null $transaction */
            $transaction = PaymentGatewayTransaction::withoutGlobalScopes()
                ->where('order_id', $orderId)
                ->lockForUpdate()
                ->first();

            if (!$transaction) {
                return null;
            }

            // Verify gross amount matches expected transaction amount
            if (abs((float) $grossAmount - (float) $transaction->gross_amount) > 0.01) {
                Log::warning('Midtrans Webhook rejected: gross_amount mismatch.', [
                    'order_id' => $orderId,
                    'expected' => (float) $transaction->gross_amount,
                    'received' => (float) $grossAmount,
                ]);
                return null;
            }

            // Strict idempotency: already settled transactions must not be processed again
            if ($transaction->transaction_status === 'settlement') {
                return $transaction;
            }

            $transaction->transaction_id = $payload['transaction_id'] ?? $transaction->transaction_id;
            $transaction->raw_payload = $payload;

            $isCaptureAccepted = $transactionStatus === 'capture' && ($fraudStatus === null || $fraudStatus === 'accept');
            if ($transactionStatus === 'settlement' || $isCaptureAccepted) {
                $transaction->transaction_status = 'settlement';
                $transaction->paid_at = Carbon::now();
                $transaction->save();

                $invoice = SubscriptionInvoice::withoutGlobalScopes()->find($transaction->subscription_invoice_id);
                if ($invoice) {
                    $this->billingService->markInvoicePaid($invoice, $transaction->payment_type);
                    app(\App\Services\Security\AuditService::class)->log(
                        $invoice->tenant_id,
                        null,
                        'subscription_invoice_paid_webhook',
                        SubscriptionInvoice::class,
                        $invoice->id,
                        ['status' => 'pending'],
                        ['status' => 'paid', 'order_id' => $orderId, 'payment_type' => $transaction->payment_type]
                    );
                }
            } elseif (in_array($transactionStatus, ['cancel', 'deny', 'expire'], true)) {
                $transaction->transaction_status = $transactionStatus;
                $transaction->save();
            }

            return $transaction;
        });
    }

    /**
     * Instant sandbox payment settlement for tests & local verification (idempotent).
     */
    public function simulateSandboxPayment(PaymentGatewayTransaction $transaction): PaymentGatewayTransaction
    {
        return DB::transaction(function () use ($transaction) {
            $locked = PaymentGatewayTransaction::withoutGlobalScopes()
                ->whereKey($transaction->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->transaction_status === 'settlement') {
                return $locked;
            }

            $locked->transaction_status = 'settlement';
            $locked->transaction_id = 'MIDTRANS-SETTLED-' . strtoupper(bin2hex(random_bytes(6)));
            $locked->paid_at = Carbon::now();
            $locked->save();

            $invoice = SubscriptionInvoice::withoutGlobalScopes()->find($locked->subscription_invoice_id);
            if ($invoice) {
                $this->billingService->markInvoicePaid($invoice, $locked->payment_type);
            }

            return $locked;
        });
    }
}

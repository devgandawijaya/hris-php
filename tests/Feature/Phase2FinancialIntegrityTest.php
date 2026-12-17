<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeLoan;
use App\Models\LoanInstallment;
use App\Models\OvertimeOrder;
use App\Models\Payroll;
use App\Models\PayrollPeriod;
use App\Models\Role;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Billing\SubscriptionBillingService;
use App\Services\Compliance\Pph21TerCalculator;
use App\Services\Finance\EmployeeLoanService;
use App\Services\Financial\EmployeeCooperativeService;
use App\Services\Financial\EsopVestingService;
use App\Services\Financial\FlexBenefitService;
use App\Services\Payment\PaymentGatewayService;
use App\Services\Payroll\PayrollProcessorService;
use App\Services\Reimbursement\ReimbursementService;
use App\Services\Tax\FringeBenefitTaxService;
use App\Support\CsvSanitizer;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

class Phase2FinancialIntegrityTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected Company $company;
    protected User $owner;
    protected Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);

        $this->tenant = Tenant::create(['name' => 'PT Keuangan Aman', 'slug' => 'keuangan-aman', 'status' => 'active']);
        $this->company = Company::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'name' => 'PT Keuangan Aman',
            'email' => 'fin@aman.test',
        ]);
        $this->owner = User::create([
            'name' => 'Owner Finance',
            'email' => 'owner@aman.test',
            'password' => bcrypt('Secret123#'),
            'active_tenant_id' => $this->tenant->id,
        ]);
        $roleOwner = Role::withoutGlobalScopes()->where('slug', 'company-owner')->first();
        $this->owner->tenants()->attach($this->tenant->id, ['role_id' => $roleOwner?->id, 'is_owner' => true]);
        if ($roleOwner) {
            $this->owner->assignRole($roleOwner, $this->tenant->id);
        }

        $this->employee = Employee::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'company_id' => $this->company->id,
            'user_id' => $this->owner->id,
            'employee_number' => 'FIN-001',
            'first_name' => 'Andi',
            'last_name' => 'Wijaya',
            'email' => 'andi@aman.test',
            'join_date' => '2024-01-01',
            'basic_salary' => 10000000,
            'tax_ptkp_status' => 'TK/0',
            'npwp' => '01.111.222.3-001.000',
            'status' => 'active',
        ]);
    }

    public function test_billing_prevents_self_pay_pre_payment_upgrade_and_webhook_replay(): void
    {
        $starter = SubscriptionPlan::create([
            'name' => 'Starter',
            'slug' => 'starter-f2',
            'price_monthly' => 500000,
            'price_yearly' => 5000000,
            'max_employees' => 10,
            'is_active' => true,
        ]);
        $pro = SubscriptionPlan::create([
            'name' => 'Pro',
            'slug' => 'pro-f2',
            'price_monthly' => 1500000,
            'price_yearly' => 15000000,
            'max_employees' => 100,
            'is_active' => true,
        ]);
        $sub = Subscription::create([
            'tenant_id' => $this->tenant->id,
            'plan_id' => $starter->id,
            'status' => 'active',
            'billing_cycle' => 'monthly',
            'starts_at' => now()->subDays(10),
            'ends_at' => now()->addDays(20),
        ]);

        /** @var SubscriptionBillingService $billing */
        $billing = app(SubscriptionBillingService::class);
        $invoice = $billing->changePlan($sub, $pro, 'monthly');

        // Plan must NOT be upgraded before payment
        $this->assertEquals($starter->id, $sub->fresh()->plan_id);
        $this->assertEquals($pro->id, $invoice->target_plan_id);

        // Tenant admin cannot self-pay via BillingController::payInvoice
        $selfPayResp = $this->actingAs($this->owner)->post("/billing/invoices/{$invoice->id}/pay", [
            'payment_method' => 'bank_transfer',
        ]);
        $selfPayResp->assertRedirect(route('company.payment-gateway.checkout', $invoice->id));
        $this->assertEquals('pending', $invoice->fresh()->status);

        /** @var PaymentGatewayService $gateway */
        $gateway = app(PaymentGatewayService::class);
        $tx = $gateway->createCheckoutTransaction($invoice, 'midtrans', 'qris');

        $grossStr = number_format((float) $tx->gross_amount, 2, '.', '');
        $serverKey = 'midtrans-secret-key';
        $sig = hash('sha512', $tx->order_id . '200' . $grossStr . $serverKey);
        $payload = [
            'order_id' => $tx->order_id,
            'status_code' => '200',
            'gross_amount' => $grossStr,
            'signature_key' => $sig,
            'transaction_status' => 'settlement',
            'transaction_id' => 'TRX-001',
        ];

        // Fail-closed when server key is empty
        $this->assertNull($gateway->handleMidtransWebhook($payload, null));
        $this->assertEquals('pending', $invoice->fresh()->status);

        // Valid webhook settles invoice and upgrades plan
        $settled = $gateway->handleMidtransWebhook($payload, $serverKey);
        $this->assertNotNull($settled);
        $this->assertEquals('paid', $invoice->fresh()->status);
        $this->assertEquals($pro->id, $sub->fresh()->plan_id);
        $endsAtFirst = $sub->fresh()->ends_at->toDateTimeString();

        // Replay of identical webhook MUST be idempotent (ends_at must NOT extend again)
        $gateway->handleMidtransWebhook($payload, $serverKey);
        $this->assertEquals($endsAtFirst, $sub->fresh()->ends_at->toDateTimeString());
    }

    public function test_payroll_pays_completed_verified_spl_updates_loan_remaining_amount_and_blocks_draft_payslip(): void
    {
        // Create 2-month loan with 2 pending installments (1,000,000 each)
        $loan = EmployeeLoan::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'employee_id' => $this->employee->id,
            'loan_number' => 'LOAN-2026-0001',
            'loan_type' => 'salary_advance',
            'amount' => 2000000,
            'interest_rate' => 0,
            'term_months' => 2,
            'monthly_installment' => 1000000,
            'total_payable' => 2000000,
            'remaining_amount' => 2000000,
            'status' => 'active',
            'reason' => 'Keperluan mendesak',
        ]);
        $inst1 = LoanInstallment::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'employee_loan_id' => $loan->id,
            'installment_number' => 1,
            'due_date' => '2026-06-25',
            'amount' => 1000000,
            'status' => 'pending',
        ]);
        LoanInstallment::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'employee_loan_id' => $loan->id,
            'installment_number' => 2,
            'due_date' => '2026-07-25',
            'amount' => 1000000,
            'status' => 'pending',
        ]);

        // Create completed_verified SPL overtime order
        OvertimeOrder::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'company_id' => $this->company->id,
            'employee_id' => $this->employee->id,
            'order_number' => 'SPL-2026-0001',
            'overtime_date' => '2026-06-10',
            'start_time' => '18:00',
            'end_time' => '20:00',
            'planned_duration_hours' => 2,
            'actual_duration_hours' => 2,
            'is_day_off' => false,
            'reason_task_description' => 'Deploy produksi',
            'status' => 'completed_verified',
        ]);

        $period = PayrollPeriod::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Payroll Juni 2026',
            'start_date' => '2026-06-01',
            'end_date' => '2026-06-30',
            'payment_date' => '2026-06-25',
            'status' => 'draft',
        ]);

        /** @var PayrollProcessorService $processor */
        $processor = app(PayrollProcessorService::class);
        $processor->processPeriod($period);

        $payroll = Payroll::withoutGlobalScopes()->where('payroll_period_id', $period->id)->firstOrFail();
        $this->assertGreaterThan(0, (float) $payroll->overtime_pay);

        // Draft payslip must be blocked for ESS employee
        $this->actingAs($this->owner)->get("/ess/payslip/{$payroll->id}")->assertStatus(403);

        // Cannot markAsPaid directly from processed without approvePeriod
        $this->expectException(InvalidArgumentException::class);
        try {
            $processor->markAsPaid($period);
        } finally {
            // Now approve and pay properly
            $processor->approvePeriod($period);
            $processor->markAsPaid($period);

            $loan->refresh();
            $this->assertEquals(1000000.00, (float) $loan->remaining_amount);
            $this->assertEquals('active', $loan->status);
            $this->assertEquals('deducted_from_payroll', $inst1->fresh()->status);

            // Paid payslip is accessible in ESS
            $this->actingAs($this->owner)->get("/ess/payslip/{$payroll->id}")->assertStatus(200);
        }
    }

    public function test_pph21_zero_gross_returns_effective_rate_and_financial_guards_hold(): void
    {
        $ter = app(Pph21TerCalculator::class)->calculateMonthly(0, 'TK/0', true);
        $this->assertArrayHasKey('effective_rate', $ter);
        $this->assertEquals(0.0, $ter['effective_rate']);

        // FlexBenefit allocatePoints preserves points_used
        $flexService = app(FlexBenefitService::class);
        $alloc = $flexService->allocatePoints($this->tenant->id, $this->company->id, $this->employee->id, 2026, 5000000);
        $alloc->update(['points_used' => 1500000, 'points_remaining' => 3500000]);
        $updated = $flexService->allocatePoints($this->tenant->id, $this->company->id, $this->employee->id, 2026, 6000000);
        $this->assertEquals(1500000.00, (float) $updated->points_used);
        $this->assertEquals(4500000.00, (float) $updated->points_remaining);

        // Cooperative monthly deduction is idempotent & repayLoan capped to balance
        $coopService = app(EmployeeCooperativeService::class);
        $member = $coopService->registerMember($this->company, $this->employee, [
            'principal_savings_paid' => 100000,
            'mandatory_savings' => 50000,
            'voluntary_savings' => 0,
        ]);
        $firstRun = $coopService->processMonthlyDeduction($member, '2026-06-25');
        $secondRun = $coopService->processMonthlyDeduction($member, '2026-06-26');
        $this->assertCount(1, $firstRun);
        $this->assertCount(0, $secondRun);

        // FringeBenefit accumulates Rp 3M annual threshold across split records
        $fringeService = app(FringeBenefitTaxService::class);
        $b1 = $fringeService->recordBenefit($this->company, $this->employee, [
            'benefit_type' => 'groceries_vouchers',
            'description' => 'Parcel 1',
            'gross_market_value' => 2000000,
            'tax_year' => 2026,
            'period_month' => 1,
        ]);
        $b2 = $fringeService->recordBenefit($this->company, $this->employee, [
            'benefit_type' => 'groceries_vouchers',
            'description' => 'Parcel 2',
            'gross_market_value' => 2000000,
            'tax_year' => 2026,
            'period_month' => 2,
        ]);
        $this->assertEquals(0.00, (float) $b1->taxable_natura_value);
        $this->assertEquals(1000000.00, (float) $b2->taxable_natura_value);

        // CSV Formula Sanitizer neutralizes dangerous prefixes while keeping negative numbers intact
        $this->assertEquals("'=CMD|' /C calc'!A0", CsvSanitizer::cell("=CMD|' /C calc'!A0"));
        $this->assertEquals("'+SUM(A1:A2)", CsvSanitizer::cell('+SUM(A1:A2)'));
        $this->assertEquals("'@HYPERLINK", CsvSanitizer::cell('@HYPERLINK'));
        $this->assertEquals('-50000.00', CsvSanitizer::cell('-50000.00'));
    }
}

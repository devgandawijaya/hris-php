<?php

namespace App\Services\Payroll;

use App\Models\CompanySetting;
use App\Models\Employee;
use App\Models\FringeBenefit;
use App\Models\LoanInstallment;
use App\Models\OvertimeOrder;
use App\Models\Payroll;
use App\Models\PayrollPeriod;
use App\Models\OvertimeRequest;
use App\Models\Reimbursement;
use App\Models\UnionDuesDeduction;
use App\Services\Compliance\BpjsCalculator;
use App\Services\Compliance\OvertimeCalculator;
use App\Services\Compliance\Pph21TerCalculator;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class PayrollProcessorService
{
    public function __construct(
        protected BpjsCalculator $bpjsCalculator,
        protected Pph21TerCalculator $pph21Calculator
    ) {}

    /**
     * Process payroll calculation for a period.
     *
     * @param PayrollPeriod $period
     * @param array|null $employeeIds
     * @return array Summary of processed payrolls
     */
    public function processPeriod(PayrollPeriod $period, ?array $employeeIds = null): array
    {
        return DB::transaction(function () use ($period, $employeeIds) {
            /** @var PayrollPeriod $lockedPeriod */
            $lockedPeriod = PayrollPeriod::withoutGlobalScopes()
                ->whereKey($period->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (in_array($lockedPeriod->status, ['approved', 'paid'], true)) {
                throw new InvalidArgumentException('Periode penggajian yang sudah disetujui atau dibayarkan tidak dapat diproses ulang.');
            }

            $query = Employee::query()
                ->where('tenant_id', $lockedPeriod->tenant_id)
                ->where('status', 'active');

            if (!empty($employeeIds)) {
                $query->whereIn('id', $employeeIds);
            }

            $employees = $query->with(['salaryComponents' => fn ($q) => $q->where('is_active', true)->with('salaryComponent')])->get();
            $companySettingsByCompany = CompanySetting::withoutGlobalScopes()
                ->where('tenant_id', $lockedPeriod->tenant_id)
                ->get()
                ->keyBy('company_id');
            $fallbackCompanySetting = $companySettingsByCompany->first();

            $processedCount = 0;
            $totalGross = 0;
            $totalNet = 0;
            $totalTax = 0;

            foreach ($employees as $employee) {
                $setting = ($employee->company_id && $companySettingsByCompany->has($employee->company_id))
                    ? $companySettingsByCompany->get($employee->company_id)
                    : $fallbackCompanySetting;
                $payroll = $this->calculateEmployeePayroll($lockedPeriod, $employee, $setting);
                $processedCount++;
                $totalGross += (float) $payroll->gross_salary;
                $totalNet += (float) $payroll->take_home_pay;
                $totalTax += (float) $payroll->pph21_tax;
            }

            $lockedPeriod->update([
                'status' => 'processed',
            ]);

            $period->refresh();

            return [
                'period_id' => $lockedPeriod->id,
                'period_name' => $lockedPeriod->name,
                'processed_employees' => $processedCount,
                'total_gross' => round($totalGross, 2),
                'total_net' => round($totalNet, 2),
                'total_tax' => round($totalTax, 2),
            ];
        });
    }

    /**
     * Calculate and persist payroll for a single employee in a period.
     */
    public function calculateEmployeePayroll(PayrollPeriod $period, Employee $employee, ?CompanySetting $preloadedCompanySetting = null): Payroll
    {
        $basicSalary = (float) $employee->basic_salary;

        // 0. Mid-month Proration for employees joining after period start or exiting before period end
        $periodStart = $period->start_date->copy()->startOfDay();
        $periodEnd = $period->end_date->copy()->startOfDay();
        $totalPeriodDays = max(1, $periodStart->diffInDays($periodEnd) + 1);
        $effectiveStart = ($employee->join_date && $employee->join_date->greaterThan($periodStart) && $employee->join_date->lessThanOrEqualTo($periodEnd))
            ? $employee->join_date->copy()->startOfDay()
            : $periodStart;
        $exitDateRaw = $employee->termination_date ?? $employee->resigned_date ?? null;
        $exitCarbon = $exitDateRaw ? \Carbon\Carbon::parse($exitDateRaw)->startOfDay() : null;
        $effectiveEnd = ($exitCarbon && $exitCarbon->lessThan($periodEnd) && $exitCarbon->greaterThanOrEqualTo($periodStart))
            ? $exitCarbon
            : $periodEnd;

        if ($effectiveStart->greaterThan($periodStart) || $effectiveEnd->lessThan($periodEnd)) {
            $activeDays = max(0, $effectiveStart->diffInDays($effectiveEnd) + 1);
            $prorationRatio = min(1.0, $activeDays / $totalPeriodDays);
            $basicSalary = round($basicSalary * $prorationRatio, 2);
        }

        // 1. Reuse eager-loaded active salary components when available to prevent N+1 queries
        if ($employee->relationLoaded('salaryComponents')) {
            $components = $employee->salaryComponents->filter(fn ($c) => (bool) $c->is_active);
        } else {
            $components = $employee->salaryComponents()
                ->where('is_active', true)
                ->with('salaryComponent')
                ->get();
        }

        $fixedAllowancesTotal = 0;
        $variableAllowancesTotal = 0;
        $customDeductionsTotal = 0;
        $itemizedAllowances = [];
        $itemizedDeductions = [];

        foreach ($components as $empComp) {
            $comp = $empComp->salaryComponent;
            if (!$comp) {
                continue;
            }
            $amount = (float) $empComp->amount;

            if ($comp->type === 'allowance') {
                if ($comp->is_fixed) {
                    $fixedAllowancesTotal += $amount;
                } else {
                    $variableAllowancesTotal += $amount;
                }
                $itemizedAllowances[] = [
                    'name' => $comp->name,
                    'is_fixed' => $comp->is_fixed,
                    'amount' => $amount,
                ];
            } elseif ($comp->type === 'deduction') {
                $customDeductionsTotal += $amount;
                $itemizedDeductions[] = [
                    'name' => $comp->name,
                    'amount' => $amount,
                ];
            }
        }

        $allowancesTotal = $fixedAllowancesTotal + $variableAllowancesTotal;
        $bpjsBaseWage = $basicSalary + $fixedAllowancesTotal;

        // 2. Fetch approved Overtime (Phase 1 OvertimeRequest + Phase 14 verified SPL OvertimeOrder)
        $legacyOvertimePay = (float) OvertimeRequest::query()
            ->where('tenant_id', $period->tenant_id)
            ->where('employee_id', $employee->id)
            ->where('status', 'approved')
            ->whereBetween('date', [$period->start_date->format('Y-m-d'), $period->end_date->format('Y-m-d')])
            ->sum('calculated_pay');

        $splOrders = OvertimeOrder::query()
            ->where('tenant_id', $period->tenant_id)
            ->where('employee_id', $employee->id)
            ->whereIn('status', ['completed_verified', 'verified'])
            ->whereBetween('overtime_date', [$period->start_date->format('Y-m-d'), $period->end_date->format('Y-m-d')])
            ->get();

        $splOvertimePay = 0.0;
        if ($splOrders->isNotEmpty()) {
            $otCalculator = app(OvertimeCalculator::class);
            foreach ($splOrders as $order) {
                $hours = (float) ($order->actual_duration_hours ?? $order->planned_duration_hours ?? 0);
                if ($hours > 0) {
                    $calc = $otCalculator->calculate($bpjsBaseWage, $hours, (bool) $order->is_day_off);
                    $splOvertimePay += (float) $calc['overtime_pay'];
                }
            }
        }

        $overtimePay = round($legacyOvertimePay + $splOvertimePay, 2);

        // 3. Fetch approved Reimbursements pending disbursement (preserve already linked ones on draft re-run)
        $existingPayroll = Payroll::query()
            ->where('tenant_id', $period->tenant_id)
            ->where('payroll_period_id', $period->id)
            ->where('employee_id', $employee->id)
            ->first();

        $reimbursements = Reimbursement::query()
            ->where('tenant_id', $period->tenant_id)
            ->where('employee_id', $employee->id)
            ->where('status', 'approved_finance')
            ->where(function ($q) use ($existingPayroll) {
                $q->whereNull('payroll_id');
                if ($existingPayroll) {
                    $q->orWhere('payroll_id', $existingPayroll->id);
                }
            })
            ->where('expense_date', '<=', $period->end_date->format('Y-m-d'))
            ->get();

        $reimbursementPay = (float) $reimbursements->sum('amount');

        // 3b. Fetch due Loan Installments for this period
        $dueInstallments = LoanInstallment::query()
            ->where('tenant_id', $period->tenant_id)
            ->where('status', 'pending')
            ->whereBetween('due_date', [$period->start_date->format('Y-m-d'), $period->end_date->format('Y-m-d')])
            ->whereHas('loan', function ($q) use ($employee) {
                $q->where('employee_id', $employee->id)
                    ->whereIn('status', ['approved', 'active']);
            })
            ->get();

        $loanDeductionTotal = (float) $dueInstallments->sum('amount');
        if ($loanDeductionTotal > 0) {
            $customDeductionsTotal += $loanDeductionTotal;
            $itemizedDeductions[] = [
                'name' => 'Potongan Cicilan Pinjaman / Kasbon',
                'amount' => $loanDeductionTotal,
            ];
        }

        // 3c. Fetch active Union Check-Off Dues
        $unionDuesTotal = (float) UnionDuesDeduction::query()
            ->where('tenant_id', $period->tenant_id)
            ->where('employee_id', $employee->id)
            ->where('is_active', true)
            ->sum('monthly_dues_amount');

        if ($unionDuesTotal > 0) {
            $customDeductionsTotal += $unionDuesTotal;
            $itemizedDeductions[] = [
                'name' => 'Iuran Serikat Pekerja (Check-Off)',
                'amount' => $unionDuesTotal,
            ];
        }

        // 3c-2. Fetch active DPLK employee contribution if enrolled
        $dplkEmployeeAmount = 0.0;
        if (class_exists(\App\Models\DplkParticipation::class)) {
            $dplk = \App\Models\DplkParticipation::query()
                ->where('tenant_id', $period->tenant_id)
                ->where('employee_id', $employee->id)
                ->where('status', 'active')
                ->first();
            if ($dplk && (float) $dplk->employee_contribution_pct > 0) {
                $dplkEmployeeAmount = round($bpjsBaseWage * ((float) $dplk->employee_contribution_pct / 100), 2);
                if ($dplkEmployeeAmount > 0) {
                    $customDeductionsTotal += $dplkEmployeeAmount;
                    $itemizedDeductions[] = [
                        'name' => 'Iuran Dana Pensiun (DPLK)',
                        'amount' => $dplkEmployeeAmount,
                    ];
                }
            }
        }

        // 3c-3. Deduct approved Unpaid Leave within this payroll period
        $unpaidLeaveDays = (int) \App\Models\LeaveRequest::query()
            ->where('tenant_id', $period->tenant_id)
            ->where('employee_id', $employee->id)
            ->where('status', 'approved')
            ->whereBetween('start_date', [$period->start_date->format('Y-m-d'), $period->end_date->format('Y-m-d')])
            ->whereHas('leaveType', fn ($q) => $q->where('is_paid', false))
            ->sum('total_days');

        if ($unpaidLeaveDays > 0 && $basicSalary > 0) {
            $unpaidDeduction = round(($basicSalary / 22) * $unpaidLeaveDays, 2);
            $customDeductionsTotal += $unpaidDeduction;
            $itemizedDeductions[] = [
                'name' => "Potongan Cuti Tanpa Upah ({$unpaidLeaveDays} hari)",
                'amount' => $unpaidDeduction,
            ];
        }

        // 3c-4. Deduct Employee Cooperative payroll-deducted transactions in this period
        if (class_exists(\App\Models\CooperativeTransaction::class)) {
            $coopDeduction = (float) \App\Models\CooperativeTransaction::query()
                ->where('tenant_id', $period->tenant_id)
                ->where('is_payroll_deducted', true)
                ->whereBetween('transaction_date', [$period->start_date->format('Y-m-d'), $period->end_date->format('Y-m-d')])
                ->whereHas('member', fn ($q) => $q->where('employee_id', $employee->id))
                ->sum('amount');

            if ($coopDeduction > 0) {
                $customDeductionsTotal += $coopDeduction;
                $itemizedDeductions[] = [
                    'name' => 'Potongan Koperasi Karyawan',
                    'amount' => $coopDeduction,
                ];
            }
        }

        // 3c-5. Include approved Flex Benefit claims for disbursement
        if (class_exists(\App\Models\FlexBenefitClaim::class)) {
            $flexPayout = (float) \App\Models\FlexBenefitClaim::query()
                ->where('tenant_id', $period->tenant_id)
                ->where('employee_id', $employee->id)
                ->where('status', 'approved')
                ->whereBetween('claim_date', [$period->start_date->format('Y-m-d'), $period->end_date->format('Y-m-d')])
                ->sum('claim_amount');
            if ($flexPayout > 0) {
                $reimbursementPay += $flexPayout;
            }
        }

        // 3d. Fetch Taxable Fringe Benefits / Pajak Natura (PMK 66/2023)
        $taxableNatura = (float) FringeBenefit::query()
            ->where('tenant_id', $period->tenant_id)
            ->where('employee_id', $employee->id)
            ->where('tax_year', (int) $period->start_date->format('Y'))
            ->where('period_month', (int) $period->start_date->format('n'))
            ->where('is_taxable_object', true)
            ->sum('taxable_natura_value');

        // 4. Base wage for BPJS (Gaji Pokok + Tunjangan Tetap) using CompanySetting if configured
        $companySetting = $preloadedCompanySetting ?? CompanySetting::withoutGlobalScopes()
            ->where('tenant_id', $period->tenant_id)
            ->when($employee->company_id, fn ($q) => $q->where('company_id', $employee->company_id))
            ->first();

        $bpjsResult = $this->bpjsCalculator->calculate(
            $bpjsBaseWage,
            $companySetting?->jkk_risk_grade ?? 'low',
            $companySetting?->bpjs_kes_max_cap ? (float) $companySetting->bpjs_kes_max_cap : null,
            $companySetting?->bpjs_tk_jp_max_cap ? (float) $companySetting->bpjs_tk_jp_max_cap : null
        );

        $bpjsTkEmployee = $bpjsResult['bpjs_tk_total_employee'];
        $bpjsTkEmployer = $bpjsResult['bpjs_tk_total_employer'];
        $bpjsKesEmployee = $bpjsResult['bpjs_kes_employee'];
        $bpjsKesEmployer = $bpjsResult['bpjs_kes_employer'];

        // 5. Gross Salary = Basic Salary + All Allowances + Overtime Pay
        // Per PP 58/2023 & PMK 168/2023, employer-paid JKK, JKM, and BPJS Kesehatan are taxable objects for PPh 21 TER
        $grossSalary = $basicSalary + $allowancesTotal + $overtimePay;
        $taxableEmployerBpjs = (float) ($bpjsResult['jkk_employer'] ?? 0)
            + (float) ($bpjsResult['jkm_employer'] ?? 0)
            + (float) $bpjsKesEmployer;
        $taxableGrossSalary = $grossSalary + $taxableNatura + $taxableEmployerBpjs;

        // 6. PPh 21 TER Calculation (PP 58/2023 & PMK 168/2023 + PMK 66/2023 Natura)
        // In December (Masa Pajak Terakhir), apply TaxReconciliation adjustment if already reconciled
        $ptkpStatus = $employee->tax_ptkp_status ?: 'TK/0';
        $hasNpwp = !empty($employee->npwp) || !empty($employee->nik_ktp);
        $taxResult = $this->pph21Calculator->calculateMonthly($taxableGrossSalary, $ptkpStatus, $hasNpwp);
        $pph21Tax = $taxResult['tax'];

        if ((int) $period->start_date->format('n') === 12) {
            $decemberRecon = \App\Models\TaxReconciliation::query()
                ->where('tenant_id', $period->tenant_id)
                ->where('employee_id', $employee->id)
                ->where('tax_year', (int) $period->start_date->format('Y'))
                ->first();
            if ($decemberRecon !== null && $decemberRecon->pph21_december_tax !== null) {
                $pph21Tax = max(0.0, (float) $decemberRecon->pph21_december_tax);
            }
        }

        // 7. Deductions total (excluding tax, separated for clean reporting)
        $deductionsTotal = $bpjsTkEmployee + $bpjsKesEmployee + $customDeductionsTotal;

        // 8. Net Take Home Pay (THP)
        // THP = Gross - Total Deductions - PPh 21 + Reimbursement
        $takeHomePay = max(0, ($grossSalary - $deductionsTotal - $pph21Tax) + $reimbursementPay);

        // 9. Structured breakdown for payslip rendering
        $breakdown = [
            'earnings' => [
                'basic_salary' => $basicSalary,
                'fixed_allowances' => $fixedAllowancesTotal,
                'variable_allowances' => $variableAllowancesTotal,
                'allowances_itemized' => $itemizedAllowances,
                'overtime_pay' => $overtimePay,
                'reimbursement_pay' => $reimbursementPay,
                'taxable_natura' => $taxableNatura,
                'gross_salary' => $grossSalary,
            ],
            'deductions' => [
                'bpjs_tk_jht_employee' => $bpjsResult['jht_employee'],
                'bpjs_tk_jp_employee' => $bpjsResult['jp_employee'],
                'bpjs_tk_total_employee' => $bpjsTkEmployee,
                'bpjs_kes_employee' => $bpjsKesEmployee,
                'pph21_tax' => $pph21Tax,
                'loan_deductions' => $loanDeductionTotal,
                'union_dues' => $unionDuesTotal,
                'custom_deductions' => $customDeductionsTotal,
                'deductions_itemized' => $itemizedDeductions,
                'total_deductions' => $deductionsTotal + $pph21Tax,
            ],
            'employer_contributions' => [
                'bpjs_tk_jht_employer' => $bpjsResult['jht_employer'],
                'bpjs_tk_jkm_employer' => $bpjsResult['jkm_employer'],
                'bpjs_tk_jkk_employer' => $bpjsResult['jkk_employer'],
                'bpjs_tk_jp_employer' => $bpjsResult['jp_employer'],
                'bpjs_tk_total_employer' => $bpjsTkEmployer,
                'bpjs_kes_employer' => $bpjsKesEmployer,
                'total_employer_contributions' => $bpjsResult['total_employer_contribution'],
            ],
            'tax_meta' => [
                'ptkp_status' => $ptkpStatus,
                'category' => $taxResult['category'],
                'ter_rate' => $taxResult['rate'],
                'effective_rate' => $taxResult['effective_rate'],
                'has_npwp' => $hasNpwp,
                'taxable_natura' => $taxableNatura,
            ],
            'net_take_home_pay' => $takeHomePay,
        ];

        // 10. Save or update payroll record
        $payroll = Payroll::updateOrCreate(
            [
                'tenant_id' => $period->tenant_id,
                'payroll_period_id' => $period->id,
                'employee_id' => $employee->id,
            ],
            [
                'company_id' => $employee->company_id,
                'basic_salary' => $basicSalary,
                'allowances_total' => $allowancesTotal,
                'overtime_pay' => $overtimePay,
                'reimbursement_pay' => $reimbursementPay,
                'gross_salary' => $grossSalary,
                'deductions_total' => $deductionsTotal,
                'bpjs_tk_employee' => $bpjsTkEmployee,
                'bpjs_tk_employer' => $bpjsTkEmployer,
                'bpjs_kes_employee' => $bpjsKesEmployee,
                'bpjs_kes_employer' => $bpjsKesEmployer,
                'pph21_tax' => $pph21Tax,
                'take_home_pay' => $takeHomePay,
                'breakdown' => $breakdown,
                'status' => 'draft',
            ]
        );

        // Attach reimbursements & due loan installments to this payroll/period
        foreach ($reimbursements as $reimbursement) {
            if ($reimbursement->payroll_id !== $payroll->id) {
                $reimbursement->update(['payroll_id' => $payroll->id]);
            }
        }

        foreach ($dueInstallments as $installment) {
            if ($installment->payroll_period_id !== $period->id) {
                $installment->update(['payroll_period_id' => $period->id]);
            }
        }

        return $payroll;
    }

    /**
     * Approve payroll period and mark all payrolls as approved.
     */
    public function approvePeriod(PayrollPeriod $period): void
    {
        DB::transaction(function () use ($period) {
            /** @var PayrollPeriod $lockedPeriod */
            $lockedPeriod = PayrollPeriod::withoutGlobalScopes()
                ->whereKey($period->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedPeriod->status !== 'processed') {
                throw new InvalidArgumentException('Hanya periode penggajian berstatus sudah diproses yang dapat disetujui.');
            }

            $lockedPeriod->update(['status' => 'approved']);
            $lockedPeriod->payrolls()->update(['status' => 'approved']);
            $period->refresh();
        });
    }

    /**
     * Mark payroll period and payrolls as paid.
     */
    public function markAsPaid(PayrollPeriod $period): void
    {
        DB::transaction(function () use ($period) {
            /** @var PayrollPeriod $lockedPeriod */
            $lockedPeriod = PayrollPeriod::withoutGlobalScopes()
                ->whereKey($period->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedPeriod->status !== 'approved') {
                throw new InvalidArgumentException('Hanya periode penggajian yang sudah disetujui yang dapat ditandai sudah dibayarkan.');
            }

            $now = now();
            $lockedPeriod->update(['status' => 'paid']);
            $lockedPeriod->payrolls()->update([
                'status' => 'paid',
                'paid_at' => $now,
            ]);

            // Mark reimbursements linked to payrolls in this period as paid
            $payrollIds = $lockedPeriod->payrolls()->pluck('id');
            Reimbursement::whereIn('payroll_id', $payrollIds)
                ->where('status', '!=', 'paid')
                ->update([
                    'status' => 'paid',
                    'paid_at' => $now,
                ]);

            // Mark loan installments linked to this payroll period as paid & update remaining_amount accurately
            $linkedInstallments = LoanInstallment::where('payroll_period_id', $lockedPeriod->id)
                ->where('status', 'pending')
                ->lockForUpdate()
                ->get();

            foreach ($linkedInstallments as $inst) {
                $inst->update([
                    'status' => 'deducted_from_payroll',
                    'paid_at' => $now,
                ]);

                $loan = \App\Models\EmployeeLoan::withoutGlobalScopes()
                    ->whereKey($inst->employee_loan_id)
                    ->lockForUpdate()
                    ->first();

                if ($loan) {
                    $newRemaining = max(0, round((float) $loan->remaining_amount - (float) $inst->amount, 2));
                    $loan->update([
                        'remaining_amount' => $newRemaining,
                        'status' => $newRemaining <= 0 ? 'completed' : $loan->status,
                    ]);
                }
            }

            $period->refresh();
        });
    }
}


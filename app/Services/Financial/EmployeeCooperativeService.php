<?php

namespace App\Services\Financial;

use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeCooperative;
use App\Models\CooperativeTransaction;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class EmployeeCooperativeService
{
    /**
     * Register an employee to the Employee Cooperative (Koperasi Karyawan)
     */
    public function registerMember($arg1, $arg2 = [], $arg3 = []): EmployeeCooperative
    {
        if ($arg1 instanceof Company) {
            $company = $arg1;
            $employee = $arg2;
            $data = is_array($arg3) ? $arg3 : [];
        } else {
            $employee = $arg1;
            $data = is_array($arg2) ? $arg2 : [];
            $company = $employee->company;
        }

        $tenantId = $employee->tenant_id;

        $existing = EmployeeCooperative::where('tenant_id', $tenantId)
            ->where('employee_id', $employee->id)
            ->first();

        if ($existing) {
            throw new InvalidArgumentException("Karyawan telah terdaftar sebagai anggota koperasi.");
        }

        $seq = EmployeeCooperative::where('tenant_id', $tenantId)->count() + 1;
        do {
            $memberNumber = sprintf('KOPKAR-%s-%04d', date('Y'), $seq++);
        } while (EmployeeCooperative::where('member_number', $memberNumber)->exists());

        $principalSavings = (float) ($data['principal_savings_paid'] ?? 100000.00);
        $mandatorySavings = (float) ($data['mandatory_savings'] ?? 50000.00);
        $voluntarySavings = (float) ($data['voluntary_savings'] ?? 0.00);

        $member = EmployeeCooperative::create([
            'tenant_id' => $tenantId,
            'company_id' => $company ? $company->id : $employee->company_id,
            'employee_id' => $employee->id,
            'member_number' => $memberNumber,
            'join_date' => Carbon::parse($data['join_date'] ?? date('Y-m-d'))->toDateString(),
            'status' => 'active',
            'mandatory_savings' => $mandatorySavings,
            'voluntary_savings' => $voluntarySavings,
            'principal_savings_paid' => $principalSavings,
            'total_accumulated_savings' => $principalSavings,
            'active_loan_balance' => 0.00,
        ]);

        // Record initial principal savings transaction
        CooperativeTransaction::create([
            'tenant_id' => $tenantId,
            'employee_cooperative_id' => $member->id,
            'transaction_type' => 'principal_saving',
            'amount' => $principalSavings,
            'transaction_date' => $member->join_date,
            'is_payroll_deducted' => true,
            'reference_notes' => 'Pembayaran Simpanan Pokok awal keanggotaan Koperasi Karyawan.',
        ]);

        return $member;
    }

    /**
     * Process monthly savings deduction via payroll (idempotent per member per year-month)
     */
    public function processMonthlyDeduction(EmployeeCooperative $member, ?string $transactionDate = null): array
    {
        $parsedDate = $transactionDate ? Carbon::parse($transactionDate) : Carbon::today();
        $tDate = $parsedDate->toDateString();

        return DB::transaction(function () use ($member, $parsedDate, $tDate) {
            /** @var EmployeeCooperative $lockedMember */
            $lockedMember = EmployeeCooperative::withoutGlobalScopes()
                ->whereKey($member->id)
                ->lockForUpdate()
                ->firstOrFail();

            // Monthly idempotency guard: prevent duplicate payroll deduction in the same month
            $alreadyDeducted = CooperativeTransaction::where('employee_cooperative_id', $lockedMember->id)
                ->where('is_payroll_deducted', true)
                ->whereIn('transaction_type', ['mandatory_saving', 'voluntary_saving'])
                ->whereYear('transaction_date', $parsedDate->year)
                ->whereMonth('transaction_date', $parsedDate->month)
                ->exists();

            if ($alreadyDeducted) {
                return [];
            }

            $transactions = [];

            // Mandatory saving
            if ((float) $lockedMember->mandatory_savings > 0) {
                $t1 = CooperativeTransaction::create([
                    'tenant_id' => $lockedMember->tenant_id,
                    'employee_cooperative_id' => $lockedMember->id,
                    'transaction_type' => 'mandatory_saving',
                    'amount' => $lockedMember->mandatory_savings,
                    'transaction_date' => $tDate,
                    'is_payroll_deducted' => true,
                    'reference_notes' => "Pemotongan rutin simpanan wajib via payroll ({$tDate}).",
                ]);
                $transactions[] = $t1;
            }

            // Voluntary saving
            if ((float) $lockedMember->voluntary_savings > 0) {
                $t2 = CooperativeTransaction::create([
                    'tenant_id' => $lockedMember->tenant_id,
                    'employee_cooperative_id' => $lockedMember->id,
                    'transaction_type' => 'voluntary_saving',
                    'amount' => $lockedMember->voluntary_savings,
                    'transaction_date' => $tDate,
                    'is_payroll_deducted' => true,
                    'reference_notes' => "Pemotongan rutin simpanan sukarela via payroll ({$tDate}).",
                ]);
                $transactions[] = $t2;
            }

            $totalDeduction = (float) $lockedMember->mandatory_savings + (float) $lockedMember->voluntary_savings;
            if ($totalDeduction > 0) {
                $lockedMember->increment('total_accumulated_savings', $totalDeduction);
            }

            $member->refresh();
            return $transactions;
        });
    }

    /**
     * Record a generic or specific cooperative transaction with locking & balance guard
     */
    public function recordTransaction(
        EmployeeCooperative $member,
        string $type,
        float $amount,
        ?string $date = null,
        bool $isPayroll = false,
        ?string $notes = null
    ): CooperativeTransaction {
        if ($amount <= 0) {
            throw new InvalidArgumentException('Nominal transaksi koperasi harus lebih besar dari Rp 0.');
        }

        $tDate = $date ? Carbon::parse($date)->toDateString() : Carbon::today()->toDateString();

        return DB::transaction(function () use ($member, $type, $amount, $tDate, $isPayroll, $notes) {
            /** @var EmployeeCooperative $lockedMember */
            $lockedMember = EmployeeCooperative::withoutGlobalScopes()
                ->whereKey($member->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($type === 'loan_repayment') {
                $activeBalance = (float) $lockedMember->active_loan_balance;
                if ($activeBalance <= 0) {
                    throw new InvalidArgumentException('Anggota koperasi ini tidak memiliki saldo pinjaman aktif untuk dilunasi.');
                }
                if ($amount > $activeBalance + 0.01) {
                    throw new InvalidArgumentException(
                        sprintf('Nominal pembayaran angsuran (Rp %s) melebihi sisa saldo pinjaman aktif (Rp %s).',
                            number_format($amount, 0, ',', '.'),
                            number_format($activeBalance, 0, ',', '.')
                        )
                    );
                }
            }

            $txn = CooperativeTransaction::create([
                'tenant_id' => $lockedMember->tenant_id,
                'employee_cooperative_id' => $lockedMember->id,
                'transaction_type' => $type,
                'amount' => $amount,
                'transaction_date' => $tDate,
                'is_payroll_deducted' => $isPayroll,
                'reference_notes' => $notes,
            ]);

            if ($type === 'loan_disbursement') {
                $lockedMember->increment('active_loan_balance', $amount);
            } elseif ($type === 'loan_repayment') {
                $newBalance = max(0, round((float) $lockedMember->active_loan_balance - $amount, 2));
                $lockedMember->update(['active_loan_balance' => $newBalance]);
            } elseif (in_array($type, ['mandatory_saving', 'voluntary_saving'], true)) {
                $lockedMember->increment('total_accumulated_savings', $amount);
            }

            $member->refresh();
            return $txn;
        });
    }

    /**
     * Get financial summary for a member
     */
    public function getMemberFinancialSummary(EmployeeCooperative $member): array
    {
        $member->refresh();

        return [
            'total_accumulated_savings' => (float) $member->total_accumulated_savings,
            'active_loan_balance' => (float) $member->active_loan_balance,
        ];
    }

    /**
     * Record monthly recurring payroll deduction for savings (backward compatibility)
     */
    public function recordMonthlyPayrollDeduction(EmployeeCooperative $member, ?string $transactionDate = null): CooperativeTransaction
    {
        $txns = $this->processMonthlyDeduction($member, $transactionDate);
        return $txns[0] ?? new CooperativeTransaction();
    }

    /**
     * Disburse loan from cooperative
     */
    public function disburseLoan(EmployeeCooperative $member, float $loanAmount, string $notes): CooperativeTransaction
    {
        return $this->recordTransaction($member, 'loan_disbursement', $loanAmount, null, false, $notes);
    }

    /**
     * Repay loan from cooperative (via payroll or cash)
     */
    public function repayLoan(EmployeeCooperative $member, float $paymentAmount): CooperativeTransaction
    {
        return $this->recordTransaction($member, 'loan_repayment', $paymentAmount, null, true, 'Pembayaran angsuran pinjaman koperasi.');
    }

    /**
     * Disburse employee welfare assistance / bereavement fund
     */
    public function disburseWelfareAid(EmployeeCooperative $member, float $amount, string $reason): CooperativeTransaction
    {
        return CooperativeTransaction::create([
            'tenant_id' => $member->tenant_id,
            'employee_cooperative_id' => $member->id,
            'transaction_type' => 'welfare_aid_disbursement',
            'amount' => $amount,
            'transaction_date' => Carbon::today()->toDateString(),
            'is_payroll_deducted' => false,
            'reference_notes' => "Penyaluran Santunan Dana Sosial: {$reason}",
        ]);
    }
}

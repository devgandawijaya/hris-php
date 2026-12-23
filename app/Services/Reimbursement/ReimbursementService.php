<?php

namespace App\Services\Reimbursement;

use App\Models\Employee;
use App\Models\Reimbursement;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;

class ReimbursementService
{
    /**
     * Submit a new reimbursement request.
     */
    public function submitClaim(
        Employee $employee,
        string $category,
        string $title,
        float $amount,
        string $expenseDate,
        ?string $description = null,
        ?UploadedFile $receipt = null
    ): Reimbursement {
        $receiptPath = null;
        if ($receipt) {
            $receiptPath = $receipt->store("tenants/{$employee->tenant_id}/reimbursements", 'local');
        }

        return Reimbursement::create([
            'tenant_id' => $employee->tenant_id,
            'employee_id' => $employee->id,
            'category' => $category,
            'title' => $title,
            'description' => $description,
            'amount' => $amount,
            'expense_date' => $expenseDate,
            'receipt_path' => $receiptPath,
            'status' => 'pending',
        ]);
    }

    /**
     * Manager approves the reimbursement request.
     */
    public function approveByManager(Reimbursement $reimbursement, User $manager): Reimbursement
    {
        return DB::transaction(function () use ($reimbursement, $manager) {
            /** @var Reimbursement $locked */
            $locked = Reimbursement::withoutGlobalScopes()->whereKey($reimbursement->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== 'pending') {
                throw new InvalidArgumentException('Hanya pengajuan reimbursement berstatus menunggu yang dapat disetujui atasan.');
            }

            $locked->update([
                'status' => 'approved_manager',
                'reviewed_by_manager_id' => $manager->id,
            ]);

            $reimbursement->refresh();
            return $reimbursement;
        });
    }

    /**
     * Finance approves the reimbursement request (ready for payment/payroll).
     */
    public function approveByFinance(Reimbursement $reimbursement, User $financeUser): Reimbursement
    {
        return DB::transaction(function () use ($reimbursement, $financeUser) {
            /** @var Reimbursement $locked */
            $locked = Reimbursement::withoutGlobalScopes()->whereKey($reimbursement->id)->lockForUpdate()->firstOrFail();

            if (!in_array($locked->status, ['pending', 'approved_manager'], true)) {
                throw new InvalidArgumentException('Pengajuan reimbursement ini tidak berada dalam tahap yang dapat disetujui tim keuangan.');
            }

            $locked->update([
                'status' => 'approved_finance',
                'reviewed_by_finance_id' => $financeUser->id,
            ]);

            $reimbursement->refresh();
            return $reimbursement;
        });
    }

    /**
     * Reject reimbursement request with reason.
     */
    public function reject(Reimbursement $reimbursement, User $reviewer, string $reason): Reimbursement
    {
        return DB::transaction(function () use ($reimbursement, $reason) {
            /** @var Reimbursement $locked */
            $locked = Reimbursement::withoutGlobalScopes()->whereKey($reimbursement->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === 'paid') {
                throw new InvalidArgumentException('Pengajuan reimbursement yang sudah dibayarkan tidak dapat ditolak.');
            }

            if ($locked->status === 'rejected') {
                throw new InvalidArgumentException('Pengajuan reimbursement ini sudah ditolak sebelumnya.');
            }

            if ($locked->payroll_id !== null) {
                $linkedPayroll = \App\Models\Payroll::withoutGlobalScopes()->with('payrollPeriod')->find($locked->payroll_id);
                if ($linkedPayroll && $linkedPayroll->payrollPeriod && in_array($linkedPayroll->payrollPeriod->status, ['approved', 'paid'], true)) {
                    throw new InvalidArgumentException('Pengajuan reimbursement yang sudah masuk dalam periode payroll disetujui/dibayar tidak dapat ditolak.');
                }
            }

            $locked->update([
                'status' => 'rejected',
                'rejection_reason' => $reason,
                'payroll_id' => null,
            ]);

            $reimbursement->refresh();
            return $reimbursement;
        });
    }

    /**
     * Mark reimbursement as paid directly (outside payroll).
     */
    public function markAsPaid(Reimbursement $reimbursement): Reimbursement
    {
        return DB::transaction(function () use ($reimbursement) {
            /** @var Reimbursement $locked */
            $locked = Reimbursement::withoutGlobalScopes()->whereKey($reimbursement->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== 'approved_finance') {
                throw new InvalidArgumentException('Hanya pengajuan reimbursement yang telah disetujui tim keuangan yang dapat dibayarkan.');
            }

            if ($locked->payroll_id !== null) {
                throw new InvalidArgumentException('Reimbursement ini sudah tertaut pada proses payroll sehingga tidak dapat dibayarkan secara terpisah.');
            }

            $locked->update([
                'status' => 'paid',
                'paid_at' => now(),
            ]);

            $reimbursement->refresh();
            return $reimbursement;
        });
    }
}


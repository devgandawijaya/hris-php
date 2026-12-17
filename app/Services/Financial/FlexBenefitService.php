<?php

namespace App\Services\Financial;

use App\Models\FlexBenefitAllocation;
use App\Models\FlexBenefitCategory;
use App\Models\FlexBenefitClaim;
use App\Models\Employee;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

class FlexBenefitService
{
    /**
     * Initialize or allocate annual flexible benefit points for an employee.
     */
    public function allocatePoints(
        int $tenantId,
        int $companyId,
        int $employeeId,
        int $periodYear,
        float $pointsAllocated = 5000000.00,
        ?int $jobGradeId = null
    ): FlexBenefitAllocation {
        return DB::transaction(function () use ($tenantId, $companyId, $employeeId, $periodYear, $pointsAllocated, $jobGradeId) {
            $existing = FlexBenefitAllocation::where('tenant_id', $tenantId)
                ->where('company_id', $companyId)
                ->where('employee_id', $employeeId)
                ->where('period_year', $periodYear)
                ->lockForUpdate()
                ->first();

            if ($existing) {
                $pointsUsed = (float) $existing->points_used;
                if ($pointsAllocated < $pointsUsed) {
                    throw new InvalidArgumentException('Alokasi plafon baru tidak boleh lebih kecil dari total poin yang sudah terpakai.');
                }

                $existing->update([
                    'job_grade_id' => $jobGradeId ?? $existing->job_grade_id,
                    'total_points_allocated' => $pointsAllocated,
                    'points_remaining' => round($pointsAllocated - $pointsUsed, 2),
                    'status' => 'active',
                ]);

                return $existing->fresh();
            }

            return FlexBenefitAllocation::create([
                'tenant_id' => $tenantId,
                'company_id' => $companyId,
                'employee_id' => $employeeId,
                'period_year' => $periodYear,
                'job_grade_id' => $jobGradeId,
                'total_points_allocated' => $pointsAllocated,
                'points_used' => 0.00,
                'points_remaining' => $pointsAllocated,
                'status' => 'active',
            ]);
        });
    }

    /**
     * Submit a flexible benefit reimbursement claim.
     */
    public function submitClaim(
        FlexBenefitAllocation $allocation,
        int $categoryId,
        float $claimAmount,
        string $claimDate,
        ?string $receiptUrl = null,
        ?string $notes = null
    ): FlexBenefitClaim {
        if ($claimAmount <= 0) {
            throw new InvalidArgumentException('Nominal klaim harus lebih besar dari Rp 0.');
        }

        if ($claimAmount > (float) $allocation->points_remaining) {
            throw new InvalidArgumentException(
                sprintf('Saldo poin flex benefit tidak mencukupi. Sisa saldo: Rp %s, nominal diajukan: Rp %s.',
                    number_format($allocation->points_remaining, 0, ',', '.'),
                    number_format($claimAmount, 0, ',', '.')
                )
            );
        }

        $category = FlexBenefitCategory::findOrFail($categoryId);

        $claimNumber = 'FLX-' . date('Y') . '-' . strtoupper(Str::random(6));

        return FlexBenefitClaim::create([
            'tenant_id' => $allocation->tenant_id,
            'flex_benefit_allocation_id' => $allocation->id,
            'flex_benefit_category_id' => $category->id,
            'employee_id' => $allocation->employee_id,
            'claim_number' => $claimNumber,
            'claim_date' => $claimDate,
            'claim_amount' => $claimAmount,
            'points_deducted' => $claimAmount, // 1 Poin = Rp 1
            'receipt_file_url' => $receiptUrl,
            'notes' => $notes,
            'status' => 'submitted',
        ]);
    }

    /**
     * Approve a claim and deduct points from allocation with pessimistic locking.
     */
    public function approveClaim(FlexBenefitClaim $claim, int $approvedByUserId): FlexBenefitClaim
    {
        return DB::transaction(function () use ($claim, $approvedByUserId) {
            /** @var FlexBenefitClaim $lockedClaim */
            $lockedClaim = FlexBenefitClaim::withoutGlobalScopes()
                ->whereKey($claim->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedClaim->status === 'approved') {
                return $lockedClaim;
            }

            if ($lockedClaim->status !== 'submitted') {
                throw new InvalidArgumentException('Hanya klaim berstatus diajukan yang dapat disetujui.');
            }

            /** @var FlexBenefitAllocation $allocation */
            $allocation = FlexBenefitAllocation::withoutGlobalScopes()
                ->whereKey($lockedClaim->flex_benefit_allocation_id)
                ->lockForUpdate()
                ->firstOrFail();

            if ((float) $lockedClaim->points_deducted > (float) $allocation->points_remaining) {
                throw new InvalidArgumentException('Sisa poin flex benefit karyawan tidak mencukupi untuk menyetujui klaim ini.');
            }

            $allocation->points_used = round((float) $allocation->points_used + (float) $lockedClaim->points_deducted, 2);
            $allocation->points_remaining = round((float) $allocation->points_remaining - (float) $lockedClaim->points_deducted, 2);
            $allocation->save();

            $lockedClaim->status = 'approved';
            $lockedClaim->approved_by_user_id = $approvedByUserId;
            $lockedClaim->save();

            $claim->refresh();
            return $claim;
        });
    }

    /**
     * Reject a claim.
     */
    public function rejectClaim(FlexBenefitClaim $claim, int $reviewedByUserId, ?string $reason = null): FlexBenefitClaim
    {
        return DB::transaction(function () use ($claim, $reviewedByUserId, $reason) {
            /** @var FlexBenefitClaim $lockedClaim */
            $lockedClaim = FlexBenefitClaim::withoutGlobalScopes()
                ->whereKey($claim->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedClaim->status !== 'submitted') {
                throw new InvalidArgumentException('Klaim yang sudah disetujui atau ditolak sebelumnya tidak dapat diubah statusnya.');
            }

            $lockedClaim->status = 'rejected';
            $lockedClaim->approved_by_user_id = $reviewedByUserId;
            if ($reason) {
                $lockedClaim->notes = ($lockedClaim->notes ? $lockedClaim->notes . " | " : '') . "Ditolak: " . $reason;
            }
            $lockedClaim->save();

            $claim->refresh();
            return $claim;
        });
    }

    /**
     * Get summary usage breakdown across categories for an employee/year.
     */
    public function getCategoryUsageBreakdown(int $tenantId, int $companyId, int $periodYear): array
    {
        $categories = FlexBenefitCategory::where('company_id', $companyId)->get();
        $breakdown = [];

        foreach ($categories as $cat) {
            $totalClaimed = (float) FlexBenefitClaim::where('tenant_id', $tenantId)
                ->where('flex_benefit_category_id', $cat->id)
                ->where('status', 'approved')
                ->whereYear('claim_date', $periodYear)
                ->sum('claim_amount');

            $breakdown[] = [
                'category_id' => $cat->id,
                'name' => $cat->name,
                'code' => $cat->code,
                'total_claimed' => $totalClaimed,
            ];
        }

        return $breakdown;
    }
}

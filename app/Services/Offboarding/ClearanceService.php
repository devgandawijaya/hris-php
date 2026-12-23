<?php

namespace App\Services\Offboarding;

use App\Models\Company;
use App\Models\Employee;
use App\Models\OffboardingClearance;
use App\Models\User;
use App\Models\WorkExperienceLetter;
use Carbon\Carbon;

class ClearanceService
{
    /**
     * Initiate offboarding clearance process for an employee.
     */
    public function initiateClearance(Employee $employee, array $data): OffboardingClearance
    {
        $clearance = new OffboardingClearance();
        $clearance->tenant_id = $employee->tenant_id;
        $clearance->company_id = $employee->company_id;
        $clearance->employee_id = $employee->id;
        $clearance->resignation_date = $data['resignation_date'] ?? date('Y-m-d');
        $clearance->last_working_day = $data['last_working_day'] ?? Carbon::parse($clearance->resignation_date)->addMonth()->toDateString();
        $clearance->separation_reason = $data['separation_reason'] ?? 'resigned';
        $clearance->hr_status = 'pending';
        $clearance->it_status = 'pending';
        $clearance->finance_status = 'pending';
        $clearance->supervisor_status = 'pending';
        $clearance->overall_status = 'in_progress';
        $clearance->save();

        return $clearance;
    }

    /**
     * Sign off a specific department (hr, it, finance, supervisor).
     */
    public function signOffDepartment(OffboardingClearance $clearance, string $department, User $officer, array $data): OffboardingClearance
    {
        $statusField = "{$department}_status";
        $notesField = "{$department}_notes";
        $byField = "{$department}_cleared_by";
        $atField = "{$department}_cleared_at";

        $clearance->$statusField = $data['status'] ?? 'cleared';
        $clearance->$notesField = $data['notes'] ?? null;
        $clearance->$byField = $officer->id;
        $clearance->$atField = now();

        // Check if all 4 departments are cleared
        if (
            $clearance->hr_status === 'cleared' &&
            $clearance->it_status === 'cleared' &&
            $clearance->finance_status === 'cleared' &&
            $clearance->supervisor_status === 'cleared'
        ) {
            $clearance->overall_status = 'completed';
            $clearance->completed_at = now();

            // Set employee status to valid enum (resigned/terminated) and revoke ESS access
            $employee = $clearance->employee;
            if ($employee) {
                $employee->end_date = $clearance->last_working_day;
                $employee->resigned_date = $employee->resigned_date ?? $clearance->last_working_day;
                $employee->termination_date = $employee->termination_date ?? $clearance->last_working_day;
                $employee->status = $clearance->separation_reason === 'terminated' ? 'terminated' : 'resigned';
                $employee->saveQuietly();

                if ($employee->user_id) {
                    $empUser = User::find($employee->user_id);
                    if ($empUser && !$empUser->is_super_admin) {
                        $isOwner = $empUser->tenants()
                            ->where('tenants.id', $employee->tenant_id)
                            ->wherePivot('is_owner', true)
                            ->exists();
                        if (!$isOwner) {
                            $empUser->tenants()->detach($employee->tenant_id);
                            if ($empUser->tenants()->count() === 0) {
                                $empUser->update(['is_active' => false, 'active_tenant_id' => null]);
                            }
                        }
                    }
                }
            }
        }

        $clearance->save();
        return $clearance;
    }

    /**
     * Generate official Indonesian Surat Pengalaman Kerja (Paklaring) pursuant to Pasal 1603p KUHPerdata.
     * Requires all 4 department clearances to be completed first.
     */
    public function issuePaklaring(OffboardingClearance $clearance, User $signer, array $options = []): WorkExperienceLetter
    {
        return \Illuminate\Support\Facades\DB::transaction(function () use ($clearance, $signer, $options) {
            /** @var OffboardingClearance $lockedClearance */
            $lockedClearance = OffboardingClearance::withoutGlobalScopes()
                ->whereKey($clearance->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedClearance->overall_status !== 'completed') {
                throw new \InvalidArgumentException('Surat Pengalaman Kerja (Paklaring) hanya dapat diterbitkan setelah seluruh tahapan clearance (HR, IT, Keuangan, dan Atasan) berstatus selesai.');
            }

            $employee = $lockedClearance->employee;
            $company = $lockedClearance->company;

            $existingLetter = WorkExperienceLetter::where('tenant_id', $company->tenant_id)
                ->where('offboarding_clearance_id', $lockedClearance->id)
                ->first();

            if ($existingLetter) {
                $letterNumber = $existingLetter->letter_number;
            } else {
                $year = date('Y');
                $month = (int) date('n');
                $romanMonths = [
                    1 => 'I', 2 => 'II', 3 => 'III', 4 => 'IV', 5 => 'V', 6 => 'VI',
                    7 => 'VII', 8 => 'VIII', 9 => 'IX', 10 => 'X', 11 => 'XI', 12 => 'XII'
                ];
                $roman = $romanMonths[$month] ?? 'I';

                $count = WorkExperienceLetter::where('company_id', $company->id)
                    ->whereYear('created_at', $year)
                    ->count() + 1;

                $sequence = str_pad((string) $count, 3, '0', STR_PAD_LEFT);
                $letterNumber = "{$sequence}/HRD-PKL/{$roman}/{$year}";
            }

            $startDate = $employee->join_date ? $employee->join_date->toDateString() : date('Y-m-d');
            $endDate = $lockedClearance->last_working_day ? $lockedClearance->last_working_day->toDateString() : date('Y-m-d');

            $positionName = $employee->position ? $employee->position->title : 'Staff';
            $departmentName = $employee->department ? $employee->department->name : 'Operasional';

            return WorkExperienceLetter::updateOrCreate(
                [
                    'tenant_id' => $company->tenant_id,
                    'offboarding_clearance_id' => $lockedClearance->id,
                ],
                [
                    'company_id' => $company->id,
                    'employee_id' => $employee->id,
                    'letter_number' => $letterNumber,
                    'signer_name' => $signer->name,
                    'signer_position' => $options['signer_position'] ?? 'Human Resource Manager',
                    'start_date' => $startDate,
                    'end_date' => $endDate,
                    'last_position' => $positionName,
                    'last_department' => $departmentName,
                    'conduct_appraisal' => $options['conduct_appraisal'] ?? 'very_good',
                    'achievement_summary' => $options['achievement_summary'] ?? 'Telah menunjukkan integritas, loyalitas, dedikasi, serta kontribusi positif selama masa pengabdian di perusahaan.',
                    'issued_date' => date('Y-m-d'),
                ]
            );
        });
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Support\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Employee extends Model
{
    use BelongsToTenant, SoftDeletes;

    protected $fillable = [
        'tenant_id',
        'company_id',
        'user_id',
        'employee_number',
        'nik_ktp',
        'nik',
        'first_name',
        'last_name',
        'email',
        'phone',
        'gender',
        'birth_place',
        'birth_date',
        'marital_status',
        'tax_ptkp_status',
        'npwp',
        'bpjs_tk_number',
        'bpjs_kes_number',
        'department_id',
        'position_id',
        'job_grade_id',
        'reports_to_id',
        'employment_status',
        'employment_type',
        'join_date',
        'end_date',
        'resigned_date',
        'termination_date',
        'bank_name',
        'bank_account_number',
        'bank_account_holder',
        'basic_salary',
        'base_salary',
        'photo_path',
        'status',
        'citizenship',
        'has_disability',
    ];

    protected $hidden = [
        'nik_ktp',
        'nik',
        'npwp',
        'bpjs_tk_number',
        'bpjs_kes_number',
        'bank_name',
        'bank_account_number',
        'bank_account_holder',
        'basic_salary',
    ];

    protected function casts(): array
    {
        return [
            'birth_date' => 'date',
            'join_date' => 'date',
            'end_date' => 'date',
            'resigned_date' => 'date',
            'termination_date' => 'date',
            'basic_salary' => 'decimal:2',
            'has_disability' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Employee $emp) {
            if (empty($emp->company_id) && !empty($emp->tenant_id)) {
                $emp->company_id = Company::withoutGlobalScopes()->where('tenant_id', $emp->tenant_id)->value('id');
            }
            if (empty($emp->first_name)) {
                if (!empty($emp->user_id)) {
                    $u = User::find($emp->user_id);
                    if ($u && !empty($u->name)) {
                        $parts = explode(' ', trim($u->name), 2);
                        $emp->first_name = $parts[0];
                        $emp->last_name = $emp->last_name ?? ($parts[1] ?? '');
                    }
                }
                if (empty($emp->first_name)) {
                    $emp->first_name = 'Karyawan';
                    $emp->last_name = $emp->last_name ?? '';
                }
            }
            if (isset($emp->attributes['base_salary'])) {
                if (empty($emp->attributes['basic_salary'])) {
                    $emp->attributes['basic_salary'] = $emp->attributes['base_salary'];
                }
                unset($emp->attributes['base_salary']);
            }
            $rawNik = $emp->attributes['nik'] ?? $emp->attributes['nik_ktp'] ?? null;
            if (empty($emp->attributes['employee_number']) && !empty($rawNik)) {
                $emp->attributes['employee_number'] = $rawNik;
            }
            if (empty($emp->attributes['nik']) && !empty($emp->attributes['employee_number'])) {
                $emp->attributes['nik'] = $emp->attributes['employee_number'];
            }
            if (empty($emp->attributes['employment_status']) && !empty($emp->attributes['employment_type'])) {
                $emp->attributes['employment_status'] = $emp->attributes['employment_type'];
            }
            if (empty($emp->attributes['employment_type']) && !empty($emp->attributes['employment_status'])) {
                $emp->attributes['employment_type'] = $emp->attributes['employment_status'];
            }
        });

        static::saving(function (Employee $emp) {
            if (isset($emp->attributes['base_salary'])) {
                if (empty($emp->attributes['basic_salary'])) {
                    $emp->attributes['basic_salary'] = $emp->attributes['base_salary'];
                }
                unset($emp->attributes['base_salary']);
            }
            $rawNik = $emp->attributes['nik'] ?? $emp->attributes['nik_ktp'] ?? null;
            if (empty($emp->attributes['employee_number']) && !empty($rawNik)) {
                $emp->attributes['employee_number'] = $rawNik;
            }
            if (empty($emp->attributes['nik']) && !empty($emp->attributes['employee_number'])) {
                $emp->attributes['nik'] = $emp->attributes['employee_number'];
            }
        });
    }

    public function getFullNameAttribute(): string
    {
        return trim("{$this->first_name} {$this->last_name}");
    }

    public function getNameAttribute(): string
    {
        return $this->full_name;
    }

    public function getPositionTitleAttribute(): string
    {
        return $this->position?->title ?? 'Staff';
    }

    public function getNikAttribute(): ?string
    {
        return $this->attributes['nik'] ?? $this->attributes['nik_ktp'] ?? $this->attributes['employee_number'] ?? null;
    }

    public function getEmploymentTypeAttribute(): string
    {
        return $this->employment_status ?? 'pkwt';
    }

    public function getDateOfBirthAttribute(): ?string
    {
        return $this->birth_date ? (is_string($this->birth_date) ? $this->birth_date : $this->birth_date->toDateString()) : null;
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function position(): BelongsTo
    {
        return $this->belongsTo(Position::class);
    }

    public function attendanceRecords(): HasMany
    {
        return $this->hasMany(AttendanceRecord::class);
    }

    public function leaveRequests(): HasMany
    {
        return $this->hasMany(LeaveRequest::class);
    }

    public function payrolls(): HasMany
    {
        return $this->hasMany(Payroll::class);
    }

    public function documents(): HasMany
    {
        return $this->hasMany(EmployeeDocument::class);
    }

    public function mutations(): HasMany
    {
        return $this->hasMany(EmployeeMutation::class);
    }

    public function overtimeRequests(): HasMany
    {
        return $this->hasMany(OvertimeRequest::class);
    }

    public function attendanceCorrections(): HasMany
    {
        return $this->hasMany(AttendanceCorrection::class);
    }

    public function salaryComponents(): HasMany
    {
        return $this->hasMany(EmployeeSalaryComponent::class);
    }

    public function reimbursements(): HasMany
    {
        return $this->hasMany(Reimbursement::class);
    }

    public function employmentContracts(): HasMany
    {
        return $this->hasMany(EmploymentContract::class);
    }

    public function activeContract(): HasOne
    {
        return $this->hasOne(EmploymentContract::class)->where('status', 'active')->latestOfMany();
    }

    public function thrRecords(): HasMany
    {
        return $this->hasMany(ThrRecord::class);
    }

    public function taxReconciliations(): HasMany
    {
        return $this->hasMany(TaxReconciliation::class);
    }

    // --- PHASE 4: TALENT RELATIONS ---

    public function companyAssets(): HasMany
    {
        return $this->hasMany(CompanyAsset::class, 'assigned_employee_id');
    }

    public function checklists(): HasMany
    {
        return $this->hasMany(OnboardingOffboardingChecklist::class);
    }

    public function exitInterview(): HasOne
    {
        return $this->hasOne(ExitInterview::class);
    }

    public function kpiGoals(): HasMany
    {
        return $this->hasMany(KpiGoal::class);
    }

    public function performanceReviews(): HasMany
    {
        return $this->hasMany(PerformanceReview::class);
    }

    public function trainingEnrollments(): HasMany
    {
        return $this->hasMany(TrainingEnrollment::class);
    }

    // --- PHASE 6: RELATIONS & ENGAGEMENT ---

    public function warnings(): HasMany
    {
        return $this->hasMany(EmployeeWarning::class)->latest('issued_date');
    }

    public function activeWarnings(): HasMany
    {
        return $this->hasMany(EmployeeWarning::class)->where('status', 'active')->where('valid_until', '>=', now()->toDateString());
    }

    public function grievances(): HasMany
    {
        return $this->hasMany(EmployeeGrievance::class)->latest();
    }

    public function helpdeskTickets(): HasMany
    {
        return $this->hasMany(HrHelpdeskTicket::class)->latest();
    }

    // --- PHASE 7: TERMINATIONS & SEVERANCE ---

    public function terminations(): HasMany
    {
        return $this->hasMany(EmployeeTermination::class)->latest('termination_date');
    }

    // --- PHASE 8: FINANCIAL WELL-BEING & RECOGNITION ---

    public function loans(): HasMany
    {
        return $this->hasMany(EmployeeLoan::class)->latest();
    }

    public function activeLoans(): HasMany
    {
        return $this->hasMany(EmployeeLoan::class)->whereIn('status', ['approved', 'active']);
    }

    public function recognitions(): HasMany
    {
        return $this->hasMany(EmployeeRecognition::class)->latest();
    }

    // --- PHASE 9: COMPETENCY & SUCCESSION ---

    public function skills(): HasMany
    {
        return $this->hasMany(EmployeeSkill::class);
    }

    public function successionNominations(): HasMany
    {
        return $this->hasMany(SuccessionCandidate::class, 'candidate_employee_id');
    }

    // --- PHASE 10: EXTENDED PROFILE, 360 FEEDBACK & PIP ---

    public function reportsTo(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'reports_to_id');
    }

    public function subordinates(): HasMany
    {
        return $this->hasMany(Employee::class, 'reports_to_id');
    }

    public function families(): HasMany
    {
        return $this->hasMany(EmployeeFamily::class);
    }

    public function educations(): HasMany
    {
        return $this->hasMany(EmployeeEducation::class);
    }

    public function educationHistories(): HasMany
    {
        return $this->educations();
    }

    public function employmentHistories(): HasMany
    {
        return $this->hasMany(EmployeeEmploymentHistory::class);
    }

    public function emergencyContacts(): HasMany
    {
        return $this->hasMany(EmployeeEmergencyContact::class);
    }

    public function feedbacks360(): HasMany
    {
        return $this->hasMany(PerformanceFeedback360::class, 'subject_employee_id');
    }

    public function givenFeedbacks360(): HasMany
    {
        return $this->hasMany(PerformanceFeedback360::class, 'reviewer_employee_id');
    }

    public function pips(): HasMany
    {
        return $this->hasMany(PerformanceImprovementPlan::class);
    }

    public function supervisedPips(): HasMany
    {
        return $this->hasMany(PerformanceImprovementPlan::class, 'supervisor_employee_id');
    }

    public function jobGrade(): BelongsTo
    {
        return $this->belongsTo(JobGrade::class);
    }

    public function businessTrips(): HasMany
    {
        return $this->hasMany(BusinessTripOrder::class);
    }

    public function offboardingClearances(): HasMany
    {
        return $this->hasMany(OffboardingClearance::class);
    }

    public function paklaringLetters(): HasMany
    {
        return $this->hasMany(WorkExperienceLetter::class);
    }

    public function taxForms1721A1(): HasMany
    {
        return $this->hasMany(TaxForm1721A1Record::class);
    }

    public function contracts(): HasMany
    {
        return $this->hasMany(EmploymentContract::class);
    }

    public function probationEvaluations(): HasMany
    {
        return $this->hasMany(ProbationEvaluation::class);
    }

    public function fwaSchedules(): HasMany
    {
        return $this->hasMany(FwaSchedule::class);
    }

    public function workplaceIncidents(): HasMany
    {
        return $this->hasMany(WorkplaceIncident::class);
    }

    public function mcuRecords(): HasMany
    {
        return $this->hasMany(EmployeeMcuRecord::class);
    }

    public function fringeBenefits(): HasMany
    {
        return $this->hasMany(FringeBenefit::class);
    }

    public function overtimeOrders(): HasMany
    {
        return $this->hasMany(OvertimeOrder::class);
    }

    // --- PHASE 15: IJP, MENTORSHIP, ASSET HANDOVER & DISABILITY ---

    public function ijpApplications(): HasMany
    {
        return $this->hasMany(IjpApplication::class);
    }

    public function menteePairs(): HasMany
    {
        return $this->hasMany(MentorshipPair::class, 'mentee_employee_id');
    }

    public function mentorPairs(): HasMany
    {
        return $this->hasMany(MentorshipPair::class, 'mentor_employee_id');
    }

    public function assetHandoverBasts(): HasMany
    {
        return $this->hasMany(AssetHandoverBast::class);
    }

    public function systemAccessRevocationLogs(): HasMany
    {
        return $this->hasMany(SystemAccessRevocationLog::class);
    }

    public function disabilityProfile(): HasOne
    {
        return $this->hasOne(EmployeeDisabilityProfile::class);
    }

    // --- PHASE 16: TKA & RPTKA, JKP, KOPERASI, CONTINUOUS ROSTER & PHI DISPUTES ---

    public function expatriatePermits(): HasMany
    {
        return $this->hasMany(ExpatriatePermit::class);
    }

    public function jkpCertifications(): HasMany
    {
        return $this->hasMany(JkpClaimCertification::class);
    }

    public function cooperativeMembership(): HasOne
    {
        return $this->hasOne(EmployeeCooperative::class);
    }

    public function shiftRosterAssignments(): HasMany
    {
        return $this->hasMany(EmployeeShiftRosterAssignment::class);
    }

    public function tripartiteDisputes(): HasMany
    {
        return $this->hasMany(TripartiteIndustrialDispute::class);
    }

    // --- PHASE 17: OUTSOURCING, PKB, PPKS, VSS & INTERNSHIP ---

    public function unionDuesDeductions(): HasMany
    {
        return $this->hasMany(UnionDuesDeduction::class);
    }

    public function vssApplications(): HasMany
    {
        return $this->hasMany(VssApplication::class);
    }

    public function dplkParticipation(): HasOne
    {
        return $this->hasOne(DplkParticipation::class);
    }

    public function mentoredInternships(): HasMany
    {
        return $this->hasMany(InternshipProgram::class, 'mentor_employee_id');
    }

    // --- PHASE 18: FLEX BENEFITS, STATUTORY THR, ESOP, COB & P2K3 ---

    public function flexBenefitAllocations(): HasMany
    {
        return $this->hasMany(FlexBenefitAllocation::class);
    }

    public function flexBenefitClaims(): HasMany
    {
        return $this->hasMany(FlexBenefitClaim::class);
    }

    public function thrDisbursements(): HasMany
    {
        return $this->hasMany(ThrDisbursement::class);
    }

    public function esopGrants(): HasMany
    {
        return $this->hasMany(EsopGrant::class);
    }

    public function cobInsurancePolicy(): HasOne
    {
        return $this->hasOne(CobInsurancePolicy::class);
    }

    // --- PHASE 19: ESG SUSTAINABILITY, COMMUTER CARBON & ERGONOMICS ---

    public function commuteProfile(): HasOne
    {
        return $this->hasOne(EmployeeCommuteProfile::class);
    }

    public function ergonomicAssessments(): HasMany
    {
        return $this->hasMany(ErgonomicAssessment::class);
    }

    public function digitalStressSurveys(): HasMany
    {
        return $this->hasMany(DigitalStressSurvey::class);
    }

    // --- PHASE 20: DISASTER RECOVERY, MULTI-REGION FAILOVER & UU PDP LAW ---

    public function pdpConsentLogs(): HasMany
    {
        return $this->hasMany(PdpConsentLog::class);
    }

    public function pdpDsarRequests(): HasMany
    {
        return $this->hasMany(PdpDsarRequest::class);
    }

    public function setBaseSalaryAttribute($value): void
    {
        $this->attributes['basic_salary'] = $value;
    }

    public function getBaseSalaryAttribute(): ?float
    {
        return isset($this->attributes['basic_salary']) ? (float) $this->attributes['basic_salary'] : null;
    }
}

<?php

namespace Tests\Feature;

use App\Models\AssetHandoverBast;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\JobApplication;
use App\Models\JobCandidate;
use App\Models\JobPosting;
use App\Models\OffboardingClearance;
use App\Models\PerformanceCycle;
use App\Models\PerformanceReview;
use App\Models\Position;
use App\Models\PositionSkillRequirement;
use App\Models\Role;
use App\Models\Skill;
use App\Models\SkillCategory;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Career\SeveranceCalculationService;
use App\Services\Offboarding\ClearanceService;
use App\Services\Offboarding\ExitAssetClearanceService;
use App\Services\Payroll\VoluntarySeparationService;
use App\Services\Probation\ProbationEvaluationService;
use App\Services\Talent\IjpMarketplaceService;
use App\Services\Talent\PerformanceService;
use App\Services\Talent\RecruitmentService;
use App\Services\Talent\SkillMatrixService;
use App\Services\Talent\SuccessionService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

class Phase4TalentAndOffboardingTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected Company $company;
    protected User $owner;
    protected Department $dept;
    protected Position $juniorPos;
    protected Position $directorPos;
    protected Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);

        $this->tenant = Tenant::create(['name' => 'PT Talenta Maju', 'slug' => 'talenta-maju', 'status' => 'active']);
        $this->company = Company::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'name' => 'PT Talenta Maju',
            'email' => 'hr@talenta.test',
        ]);
        $this->owner = User::create([
            'name' => 'HR Director',
            'email' => 'hrd@talenta.test',
            'password' => bcrypt('Secret123#'),
            'active_tenant_id' => $this->tenant->id,
        ]);
        $roleOwner = Role::withoutGlobalScopes()->where('slug', 'company-owner')->first();
        $this->owner->tenants()->attach($this->tenant->id, ['role_id' => $roleOwner?->id, 'is_owner' => true]);
        if ($roleOwner) {
            $this->owner->assignRole($roleOwner, $this->tenant->id);
        }

        $this->dept = Department::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'company_id' => $this->company->id,
            'name' => 'Engineering',
        ]);
        $this->juniorPos = Position::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'department_id' => $this->dept->id,
            'title' => 'Junior Engineer',
            'job_level' => 'staff',
        ]);
        $this->directorPos = Position::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'department_id' => $this->dept->id,
            'title' => 'VP Engineering',
            'job_level' => 'director',
        ]);

        $this->employee = Employee::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'company_id' => $this->company->id,
            'user_id' => $this->owner->id,
            'department_id' => $this->dept->id,
            'position_id' => $this->juniorPos->id,
            'employee_number' => 'TAL-001',
            'first_name' => 'Dian',
            'last_name' => 'Pratiwi',
            'email' => 'dian@talenta.test',
            'employment_status' => 'probation',
            'join_date' => '2024-01-01',
            'basic_salary' => 12000000,
            'status' => 'active',
        ]);
    }

    public function test_performance_manager_review_handles_unsaved_model_syncs_succession_and_normalizes_ijp(): void
    {
        $perfService = app(PerformanceService::class);
        $cycle = $perfService->createCycle($this->tenant->id, [
            'name' => 'Q4 2026',
            'start_date' => '2026-10-01',
            'end_date' => '2026-12-31',
        ]);

        // Unsaved firstOrNew() must NOT crash with TypeError
        $unsaved = PerformanceReview::firstOrNew([
            'tenant_id' => $this->tenant->id,
            'performance_cycle_id' => $cycle->id,
            'employee_id' => $this->employee->id,
        ]);
        $review = $perfService->submitManagerReview($unsaved, $this->owner, 90.0, 'Sangat baik');
        $this->assertEquals('completed', $review->status);
        $this->assertEquals(90.0, (float) $review->final_score);

        // Succession evaluates candidate against TARGET directorPos (requiring Leadership skill) instead of juniorPos
        $cat = SkillCategory::withoutGlobalScopes()->create(['tenant_id' => $this->tenant->id, 'name' => 'Leadership']);
        $leadSkill = Skill::withoutGlobalScopes()->create(['tenant_id' => $this->tenant->id, 'skill_category_id' => $cat->id, 'name' => 'Executive Strategy']);
        PositionSkillRequirement::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'position_id' => $this->directorPos->id,
            'skill_id' => $leadSkill->id,
            'required_level' => 5,
            'is_mandatory' => true,
        ]);

        $suggestions = app(SuccessionService::class)->suggestSuccessorsForPosition($this->tenant->id, $this->directorPos);
        $this->assertCount(1, $suggestions);
        $this->assertEquals(90.0, $suggestions[0]['performance_score']);
        // Candidate has 0/5 on directorPos Leadership skill -> skill_match_score MUST be 0 (not 100 from juniorPos!)
        $this->assertEquals(0.0, $suggestions[0]['skill_match_score']);

        // IJP normalizes 90/100 -> 4.5/5.0 against 3.5/5.0 minimum
        $ijpService = app(IjpMarketplaceService::class);
        $vacancy = $ijpService->createVacancy([
            'tenant_id' => $this->tenant->id,
            'company_id' => $this->company->id,
            'department_id' => $this->dept->id,
            'position_id' => $this->directorPos->id,
            'title' => 'VP Engineering Internal',
            'description' => 'Internal mobility',
            'requirements' => 'Min 12 months',
            'min_tenure_months' => 12,
            'min_performance_score' => 3.50,
            'application_deadline' => now()->addDays(14)->toDateString(),
        ], $this->owner->id);

        $elig = $ijpService->validateEligibility($this->employee, $vacancy);
        $this->assertTrue($elig['is_eligible']);
        $this->assertEquals(4.5, $elig['performance_score']);

        // SkillMatrix gapAnalysis returns employee_number in 'code'
        $gapResp = $this->actingAs($this->owner)->getJson("/skills/gap/{$this->employee->id}");
        $gapResp->assertStatus(200);
        $gapResp->assertJsonPath('employee.code', 'TAL-001');
    }

    public function test_recruitment_vss_clearance_severance_probation_and_tenant_scoped_session_revocation(): void
    {
        // 1. Recruitment prevents double conversion
        $posting = JobPosting::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'company_id' => $this->company->id,
            'department_id' => $this->dept->id,
            'position_id' => $this->juniorPos->id,
            'title' => 'Backend Engineer',
            'description' => 'Backend engineer role for Phase 4 test',
            'employment_type' => 'pkwt',
            'status' => 'open',
        ]);
        $candidate = JobCandidate::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'first_name' => 'Eko',
            'last_name' => 'Saputra',
            'email' => 'eko@candidate.test',
        ]);
        $application = JobApplication::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'job_posting_id' => $posting->id,
            'job_candidate_id' => $candidate->id,
            'stage' => 'offer',
        ]);

        $recruitService = app(RecruitmentService::class);
        $recruitService->convertToEmployee($application, $this->company->id, ['employee_number' => 'NEW-001']);

        $doubleConvertBlocked = false;
        try {
            $recruitService->convertToEmployee($application->fresh(), $this->company->id, ['employee_number' => 'NEW-002']);
        } catch (InvalidArgumentException) {
            $doubleConvertBlocked = true;
        }
        $this->assertTrue($doubleConvertBlocked);

        // 2. VSS enforces max_quota on approveApplication
        $vssService = app(VoluntarySeparationService::class);
        $program = $vssService->createProgram($this->company, [
            'open_date' => now()->subDay()->toDateString(),
            'close_date' => now()->addDays(10)->toDateString(),
            'max_quota' => 1,
        ]);
        $emp2 = Employee::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'company_id' => $this->company->id,
            'employee_number' => 'TAL-002',
            'first_name' => 'Fajar',
            'email' => 'fajar@talenta.test',
            'join_date' => '2022-01-01',
            'basic_salary' => 8000000,
            'status' => 'active',
        ]);
        $vssApp1 = $vssService->applyForProgram($program, $this->employee);
        $vssApp2 = $vssService->applyForProgram($program, $emp2);
        $vssService->approveApplication($vssApp1, $this->owner->id);

        $quotaBlocked = false;
        try {
            $vssService->approveApplication($vssApp2, $this->owner->id);
        } catch (InvalidArgumentException) {
            $quotaBlocked = true;
        }
        $this->assertTrue($quotaBlocked);

        // 3. ClearanceService blocks Paklaring before clearance is completed
        $clearanceService = app(ClearanceService::class);
        $clearance = $clearanceService->initiateClearance($emp2, ['resignation_date' => now()->toDateString()]);
        $paklaringBlocked = false;
        try {
            $clearanceService->issuePaklaring($clearance, $this->owner);
        } catch (InvalidArgumentException) {
            $paklaringBlocked = true;
        }
        $this->assertTrue($paklaringBlocked);

        // 4. SeveranceCalculationService rejects termination date earlier than join date
        $sevService = app(SeveranceCalculationService::class);
        $negTenureBlocked = false;
        try {
            $sevService->calculateSeverance($emp2, 'efficiency', '2020-01-01');
        } catch (InvalidArgumentException) {
            $negTenureBlocked = true;
        }
        $this->assertTrue($negTenureBlocked);

        // 5. Probation failure sets valid status 'terminated' (not 'inactive')
        $probEmp = Employee::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'company_id' => $this->company->id,
            'employee_number' => 'PROB-001',
            'first_name' => 'Gina',
            'email' => 'gina@talenta.test',
            'employment_status' => 'probation',
            'join_date' => now()->subMonths(2)->toDateString(),
            'basic_salary' => 7000000,
            'status' => 'active',
        ]);
        $eval = app(ProbationEvaluationService::class)->evaluateProbation($probEmp, $this->owner, [
            'technical_competence_score' => 50,
            'attendance_discipline_score' => 55,
            'culture_integrity_score' => 50,
        ]);
        $this->assertEquals('terminated', $probEmp->fresh()->status);
        $this->actingAs($this->owner)->get("/probation/{$eval->id}/print-sk")->assertStatus(403);

        // 6. BAST access revocation preserves other tenant's sessions for multi-tenant users
        $otherTenant = Tenant::create(['name' => 'PT Lain', 'slug' => 'pt-lain', 'status' => 'active']);
        $this->owner->tenants()->attach($otherTenant->id, ['is_owner' => true]);

        DB::table('sessions')->insert([
            [
                'id' => 'sess-tenant-current',
                'user_id' => $this->owner->id,
                'ip_address' => '127.0.0.1',
                'user_agent' => 'Test',
                'payload' => base64_encode(serialize(['active_tenant_id' => $this->tenant->id])),
                'last_activity' => time(),
            ],
            [
                'id' => 'sess-tenant-other',
                'user_id' => $this->owner->id,
                'ip_address' => '127.0.0.1',
                'user_agent' => 'Test',
                'payload' => base64_encode(serialize(['active_tenant_id' => $otherTenant->id])),
                'last_activity' => time(),
            ],
        ]);

        $bastService = app(ExitAssetClearanceService::class);
        $bast = $bastService->createBast($this->employee, [], 'IT Admin', 'IT Lead');
        $bastService->signAndCompleteBast($bast, 'EMP-SIG', 'OFF-SIG');

        $this->assertDatabaseMissing('sessions', ['id' => 'sess-tenant-current']);
        $this->assertDatabaseHas('sessions', ['id' => 'sess-tenant-other']);
    }
}

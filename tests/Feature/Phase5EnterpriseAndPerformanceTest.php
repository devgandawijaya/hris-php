<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Company;
use App\Models\CompanyIpWhitelist;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmploymentContract;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\PayrollPeriod;
use App\Models\Position;
use App\Models\PositionSkillRequirement;
use App\Models\Role;
use App\Models\Skill;
use App\Models\SkillCategory;
use App\Models\EmployeeSkill;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Compliance\PdpComplianceService;
use App\Services\Contract\ContractService;
use App\Services\Infrastructure\DisasterRecoveryService;
use App\Services\Security\ZeroTrustSecurityService;
use App\Services\Talent\SkillMatrixService;
use App\Services\Workflow\WorkflowEngineService;
use App\Tenancy\TenantManager;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

class Phase5EnterpriseAndPerformanceTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected Company $company;
    protected Department $dept;
    protected Position $pos;
    protected User $owner;
    protected User $hrUser;
    protected User $regularUser;
    protected Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);

        $this->tenant = Tenant::create([
            'name' => 'PT Phase 5 Enterprise',
            'slug' => 'phase5-enterprise',
            'status' => 'active',
        ]);

        $this->company = Company::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'name' => 'PT Phase 5 Enterprise',
            'email' => 'ops@phase5.test',
        ]);

        $plan = SubscriptionPlan::create([
            'name' => 'Enterprise',
            'slug' => 'p5-enterprise',
            'price_monthly' => 2000000,
            'price_yearly' => 20000000,
            'max_employees' => 500,
            'max_admins' => 20,
            'storage_limit_mb' => 10240,
            'is_active' => true,
        ]);

        Subscription::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'plan_id' => $plan->id,
            'status' => 'active',
            'billing_cycle' => 'monthly',
            'starts_at' => now(),
            'ends_at' => now()->addMonth(),
        ]);

        $ownerRole = Role::where('slug', 'company-owner')->first();
        $hrRole = Role::where('slug', 'hr-manager')->first();
        $empRole = Role::where('slug', 'employee')->first();

        $this->owner = User::create([
            'name' => 'Owner P5',
            'email' => 'owner@phase5.test',
            'password' => bcrypt('Secret123!'),
            'active_tenant_id' => $this->tenant->id,
        ]);
        $this->owner->tenants()->attach($this->tenant->id, ['role_id' => $ownerRole?->id, 'is_owner' => true]);
        $this->owner->assignRole($ownerRole, $this->tenant->id);

        $this->hrUser = User::create([
            'name' => 'HR P5',
            'email' => 'hr@phase5.test',
            'password' => bcrypt('Secret123!'),
            'active_tenant_id' => $this->tenant->id,
        ]);
        $this->hrUser->tenants()->attach($this->tenant->id, ['role_id' => $hrRole?->id, 'is_owner' => false]);
        $this->hrUser->assignRole($hrRole, $this->tenant->id);

        $this->regularUser = User::create([
            'name' => 'Employee P5',
            'email' => 'emp@phase5.test',
            'password' => bcrypt('Secret123!'),
            'active_tenant_id' => $this->tenant->id,
        ]);
        $this->regularUser->tenants()->attach($this->tenant->id, ['role_id' => $empRole?->id, 'is_owner' => false]);
        $this->regularUser->assignRole($empRole, $this->tenant->id);

        app(TenantManager::class)->setCurrentTenant($this->tenant);

        $this->dept = Department::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'company_id' => $this->company->id,
            'name' => 'Platform Engineering',
            'code' => 'ENG',
        ]);

        $this->pos = Position::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'department_id' => $this->dept->id,
            'title' => 'Staff Engineer',
            'job_level' => 'Specialist',
        ]);

        $this->employee = Employee::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'company_id' => $this->company->id,
            'user_id' => $this->regularUser->id,
            'employee_number' => 'P5-001',
            'nik_ktp' => '3171000000000501',
            'first_name' => 'Raka',
            'last_name' => 'Wijaya',
            'email' => 'emp@phase5.test',
            'gender' => 'male',
            'marital_status' => 'single',
            'tax_ptkp_status' => 'TK/0',
            'department_id' => $this->dept->id,
            'position_id' => $this->pos->id,
            'employment_status' => 'pkwtt',
            'join_date' => now()->subYears(2)->toDateString(),
            'basic_salary' => 12000000,
            'status' => 'active',
        ]);
    }

    public function test_workflow_engine_enforces_approver_role_and_prevents_double_approval(): void
    {
        $service = app(WorkflowEngineService::class);
        $service->createWorkflow($this->tenant->id, 'Cuti 2 Tahap', 'leave', ['hr-manager', 'company-owner']);

        $leaveType = LeaveType::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Cuti Tahunan',
            'code' => 'AL',
            'default_quota' => 12,
        ]);

        $leaveRequest = LeaveRequest::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'employee_id' => $this->employee->id,
            'leave_type_id' => $leaveType->id,
            'start_date' => now()->addDays(2)->toDateString(),
            'end_date' => now()->addDays(3)->toDateString(),
            'total_days' => 2,
            'reason' => 'Urusan keluarga',
            'status' => 'pending',
        ]);

        $approval = $service->initiateApproval($leaveRequest, 'leave');

        // Unauthorized regular employee cannot approve step 1
        $blockedRegular = false;
        try {
            $service->approve($approval, $this->regularUser);
        } catch (InvalidArgumentException) {
            $blockedRegular = true;
        }
        $this->assertTrue($blockedRegular);

        // Step 1 requires hr-manager (owner cannot jump ahead on step 1)
        $blockedOwnerStep1 = false;
        try {
            $service->approve($approval, $this->owner);
        } catch (InvalidArgumentException) {
            $blockedOwnerStep1 = true;
        }
        $this->assertTrue($blockedOwnerStep1);

        // HR Manager approves step 1 -> moves to step 2
        $afterStep1 = $service->approve($approval, $this->hrUser, 'OK HR');
        $this->assertEquals(2, $afterStep1->current_step);
        $this->assertEquals('pending', $afterStep1->status);

        // Company Owner approves step 2 -> finalized
        $afterStep2 = $service->approve($afterStep1, $this->owner, 'OK Owner');
        $this->assertEquals('approved', $afterStep2->status);

        // Double approval on finalized request is rejected
        $blockedDouble = false;
        try {
            $service->approve($afterStep2, $this->owner, 'Duplicate');
        } catch (InvalidArgumentException) {
            $blockedDouble = true;
        }
        $this->assertTrue($blockedDouble);
    }

    public function test_contract_get_index_does_not_mutate_db_and_sensitive_mutations_write_audit_logs(): void
    {
        $contract = EmploymentContract::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'employee_id' => $this->employee->id,
            'contract_number' => 'PKWT-P5-001',
            'type' => 'pkwt',
            'start_date' => now()->subMonths(11)->toDateString(),
            'end_date' => now()->addDays(10)->toDateString(),
            'monthly_wage' => 12000000,
            'status' => 'active',
            'compensation_calculated' => 12000000,
            'compensation_paid' => false,
            'renewal_count' => 0,
        ]);

        // GET /contracts must NOT mutate status in database
        $resp = $this->actingAs($this->owner)->get('/contracts');
        $resp->assertStatus(200);
        $this->assertEquals('active', $contract->fresh()->status);

        // Explicit batch job method DOES update expiring contract cleanly
        $updatedCount = app(ContractService::class)->updateExpiringContracts($this->tenant->id, 30);
        $this->assertEquals(1, $updatedCount);
        $this->assertEquals('expiring_soon', $contract->fresh()->status);

        // Sensitive mutations write AuditLog entries
        $period = PayrollPeriod::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Desember 2026',
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-31',
            'payment_date' => '2026-12-28',
            'status' => 'draft',
        ]);

        $this->actingAs($this->owner)->post("/payroll/{$period->id}/process")->assertRedirect();
        $this->assertDatabaseHas('audit_logs', [
            'tenant_id' => $this->tenant->id,
            'action' => 'payroll_period_processed',
            'auditable_id' => $period->id,
        ]);

        $this->actingAs($this->owner)->post("/contracts/{$contract->id}/mark-compensation")->assertRedirect();
        $this->assertDatabaseHas('audit_logs', [
            'tenant_id' => $this->tenant->id,
            'action' => 'contract_compensation_paid',
            'auditable_id' => $contract->id,
        ]);

        $this->actingAs($this->owner)->put("/employees/{$this->employee->id}", [
            'employee_number' => 'P5-001',
            'first_name' => 'Raka',
            'last_name' => 'Wijaya',
            'email' => 'emp@phase5.test',
            'gender' => 'male',
            'marital_status' => 'married',
            'tax_ptkp_status' => 'K/0',
            'employment_status' => 'pkwtt',
            'join_date' => $this->employee->join_date->toDateString(),
            'basic_salary' => 15000000,
            'status' => 'active',
        ])->assertRedirect();

        $this->assertDatabaseHas('audit_logs', [
            'tenant_id' => $this->tenant->id,
            'action' => 'employee_updated',
            'auditable_id' => $this->employee->id,
        ]);
    }

    public function test_honest_dr_failover_persistence_zero_trust_pdp_and_batched_skill_overview(): void
    {
        // 1. DR failover persists across subsequent getOrCreateConfig()
        $drService = new DisasterRecoveryService();
        $config = $drService->getOrCreateConfig($this->company, 'ap-southeast-3 (Jakarta)', 'ap-southeast-1 (Singapore)');
        $drService->triggerFailover($config);

        $reloaded = $drService->getOrCreateConfig($this->company);
        $this->assertEquals('failed_over', $reloaded->health_status);
        $this->assertEquals('ap-southeast-1 (Singapore)', $reloaded->primary_region);

        // 2. ZeroTrust reflects actual runtime controls (IP whitelist raises score)
        $ztService = new ZeroTrustSecurityService();
        $before = $ztService->auditDataProtectionSecurity($this->company);
        $this->assertFalse($before['zero_trust_status']['session_ip_geofencing']);

        CompanyIpWhitelist::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'ip_address' => '180.252.10.1',
            'label' => 'HQ VPN',
            'is_active' => true,
        ]);
        $after = $ztService->auditDataProtectionSecurity($this->company);
        $this->assertTrue($after['zero_trust_status']['session_ip_geofencing']);
        $this->assertGreaterThan($before['overall_security_score'], $after['overall_security_score']);

        // 3. PDP breach does not fabricate notification timestamps
        $breach = (new PdpComplianceService())->recordDataBreach(
            $this->company,
            'credential_leak',
            5,
            'Test breach',
            'Revoke credentials'
        );
        $this->assertEquals('investigating', $breach->status);
        $this->assertNull($breach->authority_notified_at);

        // 4. Batched SkillMatrixService department overview
        $cat = SkillCategory::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Backend',
        ]);
        $skill = Skill::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'skill_category_id' => $cat->id,
            'name' => 'Laravel Security',
        ]);
        PositionSkillRequirement::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'position_id' => $this->pos->id,
            'skill_id' => $skill->id,
            'required_level' => 4,
            'is_mandatory' => true,
        ]);
        EmployeeSkill::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'employee_id' => $this->employee->id,
            'skill_id' => $skill->id,
            'current_level' => 3,
        ]);

        $overview = (new SkillMatrixService())->getDepartmentCompetencyOverview($this->tenant->id, $this->dept->id);
        $this->assertEquals(1, $overview['total_employees']);
        $this->assertEquals(75.0, $overview['average_match_score']);
        $this->assertEquals(0, $overview['high_readiness_count']);
        $this->assertEquals(1, $overview['gap_count']);
    }
}

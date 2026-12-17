<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyIpWhitelist;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Holiday;
use App\Models\LeaveType;
use App\Models\PayrollPeriod;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Integration\EnterpriseApiService;
use App\Services\Integration\WebhookService;
use App\Services\SuperAdmin\ImpersonationService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

class Phase1SecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenantA;
    protected Company $companyA;
    protected User $ownerA;
    protected Employee $empA;

    protected Tenant $tenantB;
    protected Company $companyB;
    protected User $ownerB;
    protected Employee $empB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);

        $this->tenantA = Tenant::create(['name' => 'Tenant Alpha', 'slug' => 'tenant-alpha', 'status' => 'active']);
        $this->companyA = Company::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenantA->id,
            'name' => 'PT Alpha',
            'email' => 'alpha@example.com',
        ]);
        $this->ownerA = User::create([
            'name' => 'Owner Alpha',
            'email' => 'owner@alpha.test',
            'password' => bcrypt('Secret123#'),
            'active_tenant_id' => $this->tenantA->id,
        ]);
        $ownerRole = Role::withoutGlobalScopes()->where('slug', 'company-owner')->first();
        $this->ownerA->tenants()->attach($this->tenantA->id, ['role_id' => $ownerRole?->id, 'is_owner' => true]);
        if ($ownerRole) {
            $this->ownerA->assignRole($ownerRole, $this->tenantA->id);
        }
        $this->empA = Employee::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenantA->id,
            'company_id' => $this->companyA->id,
            'user_id' => $this->ownerA->id,
            'employee_number' => 'ALPHA-001',
            'nik_ktp' => '3171010101900001',
            'npwp' => '01.234.567.8-001.000',
            'bank_name' => 'BCA',
            'bank_account_number' => '1234567890',
            'basic_salary' => 15000000,
            'first_name' => 'Alpha',
            'last_name' => 'One',
            'email' => 'emp@alpha.test',
            'join_date' => '2025-01-01',
            'status' => 'active',
        ]);

        $this->tenantB = Tenant::create(['name' => 'Tenant Beta', 'slug' => 'tenant-beta', 'status' => 'active']);
        $this->companyB = Company::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenantB->id,
            'name' => 'PT Beta',
            'email' => 'beta@example.com',
        ]);
        $this->ownerB = User::create([
            'name' => 'Owner Beta',
            'email' => 'owner@beta.test',
            'password' => bcrypt('Secret123#'),
            'active_tenant_id' => $this->tenantB->id,
        ]);
        $this->ownerB->tenants()->attach($this->tenantB->id, ['role_id' => $ownerRole?->id, 'is_owner' => true]);
        if ($ownerRole) {
            $this->ownerB->assignRole($ownerRole, $this->tenantB->id);
        }
        $this->empB = Employee::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenantB->id,
            'company_id' => $this->companyB->id,
            'user_id' => $this->ownerB->id,
            'employee_number' => 'BETA-001',
            'first_name' => 'Beta',
            'last_name' => 'Two',
            'email' => 'emp@beta.test',
            'join_date' => '2025-01-01',
            'basic_salary' => 12000000,
            'status' => 'active',
        ]);
    }

    public function test_route_model_binding_blocks_cross_tenant_idor(): void
    {
        $periodB = PayrollPeriod::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenantB->id,
            'name' => 'Payroll Beta Rahasia',
            'start_date' => '2026-01-01',
            'end_date' => '2026-01-31',
            'payment_date' => '2026-01-25',
            'status' => 'draft',
        ]);

        $response = $this->actingAs($this->ownerA)->get("/payroll/{$periodB->id}");
        $response->assertStatus(404);
    }

    public function test_x_tenant_id_header_does_not_poison_session(): void
    {
        $response = $this->actingAs($this->ownerA)
            ->withHeaders(['X-Tenant-ID' => (string) $this->tenantB->id])
            ->get('/dashboard');

        $response->assertStatus(200);
        $this->assertEquals($this->tenantA->id, session('active_tenant_id'));
        $response->assertHeader('X-Request-ID');
    }

    public function test_tenant_ip_whitelist_does_not_block_dashboard_access(): void
    {
        CompanyIpWhitelist::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenantA->id,
            'ip_address' => '203.0.113.10',
            'label' => 'Reference only',
            'is_active' => true,
        ]);

        $this->actingAs($this->ownerA)->get('/dashboard')->assertStatus(200);
    }

    public function test_auditor_role_is_strictly_read_only(): void
    {
        $auditor = User::create([
            'name' => 'Internal Auditor',
            'email' => 'auditor@alpha.test',
            'password' => bcrypt('Secret123#'),
            'active_tenant_id' => $this->tenantA->id,
        ]);
        $auditorRole = Role::withoutGlobalScopes()->where('slug', 'auditor')->firstOrFail();
        $auditor->tenants()->attach($this->tenantA->id, ['role_id' => $auditorRole->id, 'is_owner' => false]);
        $auditor->assignRole($auditorRole, $this->tenantA->id);

        $this->actingAs($auditor)->get('/dashboard')->assertStatus(200);

        $writeResponse = $this->actingAs($auditor)->post('/organization/departments', [
            'name' => 'Departemen Ilegal',
        ]);
        $writeResponse->assertStatus(403);
    }

    public function test_team_leader_is_blocked_from_sensitive_financial_and_security_routes(): void
    {
        $leader = User::create([
            'name' => 'Team Leader',
            'email' => 'leader@alpha.test',
            'password' => bcrypt('Secret123#'),
            'active_tenant_id' => $this->tenantA->id,
        ]);
        $leaderRole = Role::withoutGlobalScopes()->where('slug', 'team-leader')->firstOrFail();
        $leader->tenants()->attach($this->tenantA->id, ['role_id' => $leaderRole->id, 'is_owner' => false]);
        $leader->assignRole($leaderRole, $this->tenantA->id);

        $this->actingAs($leader)->get('/dashboard')->assertStatus(200);
        $this->actingAs($leader)->get('/payroll')->assertStatus(403);
        $this->actingAs($leader)->get('/billing')->assertStatus(403);
        $this->actingAs($leader)->get('/security')->assertStatus(403);
    }

    public function test_is_super_admin_cannot_be_mass_assigned(): void
    {
        $user = User::create([
            'name' => 'Attacker',
            'email' => 'attacker@alpha.test',
            'password' => bcrypt('Secret123#'),
            'is_super_admin' => true,
        ]);

        $this->assertFalse((bool) $user->fresh()->is_super_admin);
    }

    public function test_expired_tenant_regular_employee_gets_403_without_redirect_loop(): void
    {
        $this->tenantA->update(['status' => 'expired']);

        $regularUser = User::create([
            'name' => 'Staff Biasa',
            'email' => 'staff@alpha.test',
            'password' => bcrypt('Secret123#'),
            'active_tenant_id' => $this->tenantA->id,
        ]);
        $empRole = Role::withoutGlobalScopes()->where('slug', 'employee')->firstOrFail();
        $regularUser->tenants()->attach($this->tenantA->id, ['role_id' => $empRole->id, 'is_owner' => false]);
        $regularUser->assignRole($empRole, $this->tenantA->id);

        // Regular employee gets 403 (no redirect loop to /billing)
        $this->actingAs($regularUser)->get('/ess/dashboard')->assertStatus(403);

        // Owner still gets redirected to /billing
        $this->actingAs($this->ownerA)->get('/dashboard')->assertRedirect(route('company.billing.index'));
    }

    public function test_tenant_switch_blocks_switching_to_suspended_tenant(): void
    {
        $this->tenantB->update(['status' => 'suspended']);
        $this->ownerA->tenants()->attach($this->tenantB->id, ['is_owner' => false]);

        $response = $this->actingAs($this->ownerA)
            ->from('/dashboard')
            ->post("/switch-tenant/{$this->tenantB->id}");

        $response->assertRedirect('/dashboard');
        $response->assertSessionHas('error');
        $this->assertEquals($this->tenantA->id, $this->ownerA->fresh()->active_tenant_id);
    }

    public function test_super_admin_can_impersonate_and_leave_suspended_tenant(): void
    {
        $this->tenantB->update(['status' => 'suspended']);
        $superAdmin = User::create([
            'name' => 'Super Admin',
            'email' => 'sa@rihris.test',
            'password' => bcrypt('Secret123#'),
        ]);
        $superAdmin->forceFill(['is_super_admin' => true])->save();

        $startResponse = $this->actingAs($superAdmin)->post("/super-admin/impersonate/{$this->tenantB->id}");
        $startResponse->assertRedirect(route('company.dashboard'));

        // Impersonating Super Admin is NOT locked out of suspended tenant dashboard
        $this->get('/dashboard')->assertStatus(200);

        // Can leave impersonation cleanly
        $leaveResponse = $this->post('/super-admin/impersonate/leave');
        $leaveResponse->assertRedirect(route('super.admin.companies.show', $this->tenantB->id));
        $this->assertTrue(auth()->user()->is_super_admin);
    }

    public function test_webhook_service_blocks_ssrf_targets(): void
    {
        /** @var WebhookService $service */
        $service = app(WebhookService::class);

        $blockedUrls = [
            'http://127.0.0.1/hook',
            'http://169.254.169.254/latest/meta-data/',
            'http://10.0.0.5/internal',
            'http://192.168.1.1/admin',
            'http://localhost:8080/webhook',
            'file:///etc/passwd',
        ];

        foreach ($blockedUrls as $url) {
            try {
                $service->createSubscription($this->tenantA->id, 'SSRF Test', $url, ['*']);
                $this->fail("Expected SSRF URL to be rejected: {$url}");
            } catch (InvalidArgumentException $e) {
                $this->assertNotEmpty($e->getMessage());
            }
        }
    }

    public function test_employee_api_hides_sensitive_pii_and_blocks_suspended_tenant(): void
    {
        /** @var EnterpriseApiService $apiService */
        $apiService = app(EnterpriseApiService::class);
        $key = $apiService->generateApiKey($this->tenantA->id, 'ERP Key', ['*'])['plain_key'];

        CompanyIpWhitelist::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenantA->id,
            'ip_address' => '203.0.113.10',
            'label' => 'Reference only',
            'is_active' => true,
        ]);

        $res = $this->withHeaders(['X-API-KEY' => $key])->getJson("/api/v1/employees/{$this->empA->id}");
        $res->assertStatus(200);
        $res->assertHeader('X-Request-ID');
        $res->assertJsonPath('data.employee_number', 'ALPHA-001');
        $res->assertJsonMissingPath('data.nik_ktp');
        $res->assertJsonMissingPath('data.npwp');
        $res->assertJsonMissingPath('data.bank_account_number');
        $res->assertJsonMissingPath('data.basic_salary');

        // Suspend tenant -> API immediately returns 403
        $this->tenantA->update(['status' => 'suspended']);
        $suspendedRes = $this->withHeaders(['X-API-KEY' => $key])->getJson('/api/v1/employees');
        $suspendedRes->assertStatus(403);
    }

    public function test_tenant_admin_cannot_delete_global_national_holiday(): void
    {
        $globalHoliday = Holiday::withoutGlobalScopes()->create([
            'tenant_id' => null,
            'name' => 'Hari Kemerdekaan RI',
            'date' => '2026-08-17',
            'is_joint_leave' => false,
        ]);

        $tenantHoliday = Holiday::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenantA->id,
            'name' => 'Libur Ulang Tahun Perusahaan',
            'date' => '2026-09-01',
            'is_joint_leave' => false,
        ]);

        $respGlobal = $this->actingAs($this->ownerA)->delete("/attendance/holidays/{$globalHoliday->id}");
        $respGlobal->assertSessionHas('error');
        $this->assertDatabaseHas('holidays', ['id' => $globalHoliday->id]);

        $respTenant = $this->actingAs($this->ownerA)->delete("/attendance/holidays/{$tenantHoliday->id}");
        $respTenant->assertSessionHas('success');
        $this->assertDatabaseMissing('holidays', ['id' => $tenantHoliday->id]);
    }

    public function test_cross_tenant_exists_validation_is_blocked(): void
    {
        $leaveTypeB = LeaveType::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenantB->id,
            'name' => 'Cuti Khusus Beta',
            'code' => 'CKB',
            'days_allowed' => 5,
            'is_paid' => true,
        ]);

        $deptB = Department::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenantB->id,
            'company_id' => $this->companyB->id,
            'name' => 'Dept Rahasia Beta',
        ]);

        // ESS submitLeave with Tenant B's leave_type_id must fail validation
        $leaveResp = $this->actingAs($this->ownerA)->post('/ess/leave', [
            'leave_type_id' => $leaveTypeB->id,
            'start_date' => now()->addDay()->toDateString(),
            'end_date' => now()->addDays(2)->toDateString(),
            'reason' => 'Coba injeksi lintas tenant',
        ]);
        $leaveResp->assertSessionHasErrors('leave_type_id');

        // Company position creation with Tenant B's department_id must fail validation
        $posResp = $this->actingAs($this->ownerA)->post('/organization/positions', [
            'title' => 'Jabatan Ilegal',
            'department_id' => $deptB->id,
            'job_level' => 'staff',
        ]);
        $posResp->assertSessionHasErrors('department_id');
    }
}

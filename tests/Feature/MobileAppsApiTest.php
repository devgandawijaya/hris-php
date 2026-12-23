<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Company;
use App\Models\CompanyAnnouncement;
use App\Models\CompanySetting;
use App\Models\Department;
use App\Models\Employee;
use App\Models\LeaveType;
use App\Models\Payroll;
use App\Models\PayrollPeriod;
use App\Models\Position;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class MobileAppsApiTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected Company $company;
    protected User $empUser;
    protected User $managerUser;
    protected Employee $employee;
    protected LeaveType $annualLeave;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);

        $this->tenant = Tenant::create([
            'name' => 'PT Giggs Mobile Indonesia',
            'slug' => 'giggs-mobile-id',
            'status' => 'active',
        ]);

        $this->company = Company::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'name' => 'PT Giggs Mobile Indonesia',
            'email' => 'hr@giggsmobile.id',
        ]);

        CompanySetting::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'company_id' => $this->company->id,
            'late_tolerance_minutes' => 15,
        ]);

        Branch::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'company_id' => $this->company->id,
            'name' => 'HQ Jakarta',
            'latitude' => -6.2088000,
            'longitude' => 106.8456000,
            'radius_meters' => 150,
        ]);

        $dept = Department::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'company_id' => $this->company->id,
            'name' => 'Engineering',
            'code' => 'ENG',
        ]);

        $pos = Position::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'department_id' => $dept->id,
            'title' => 'Mobile Developer',
        ]);

        $empRole = Role::where('slug', 'employee')->firstOrFail();
        $mgrRole = Role::where('slug', 'hr-manager')->firstOrFail();

        $this->empUser = User::create([
            'name' => 'Raka Pratama',
            'email' => 'raka@giggsmobile.id',
            'password' => Hash::make('Password123#'),
            'active_tenant_id' => $this->tenant->id,
            'is_active' => true,
        ]);
        $this->empUser->tenants()->attach($this->tenant->id, ['role_id' => $empRole->id, 'is_owner' => false]);
        $this->empUser->assignRole($empRole, $this->tenant->id);

        $this->managerUser = User::create([
            'name' => 'Dina Kusuma',
            'email' => 'dina@giggsmobile.id',
            'password' => Hash::make('Password123#'),
            'active_tenant_id' => $this->tenant->id,
            'is_active' => true,
        ]);
        $this->managerUser->tenants()->attach($this->tenant->id, ['role_id' => $mgrRole->id, 'is_owner' => true]);
        $this->managerUser->assignRole($mgrRole, $this->tenant->id);

        $this->employee = Employee::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'company_id' => $this->company->id,
            'user_id' => $this->empUser->id,
            'department_id' => $dept->id,
            'position_id' => $pos->id,
            'employee_number' => 'MOB-001',
            'first_name' => 'Raka',
            'last_name' => 'Pratama',
            'email' => 'raka@giggsmobile.id',
            'gender' => 'male',
            'marital_status' => 'single',
            'tax_ptkp_status' => 'TK/0',
            'employment_status' => 'pkwtt',
            'join_date' => '2025-01-10',
            'basic_salary' => 10000000,
            'status' => 'active',
        ]);

        $this->annualLeave = LeaveType::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Cuti Tahunan',
            'code' => 'AL',
            'days_allowed' => 12,
            'is_paid' => true,
        ]);
    }

    public function test_mobile_health_and_openapi_spec_are_publicly_accessible(): void
    {
        $this->getJson('/api/mobile/v1/health')
            ->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('service', 'Giggs Mobile Apps API v1');

        $this->getJson('/api/mobile/v1/openapi.json')
            ->assertStatus(200)
            ->assertJsonPath('openapi', '3.1.0')
            ->assertJsonPath('info.title', 'Giggs Mobile Apps API (ESS)')
            ->assertJsonStructure(['paths' => ['/auth/login', '/attendance/clock', '/payslips']]);
    }

    public function test_mobile_full_ess_lifecycle_and_manager_approval(): void
    {
        // 1. Login as Employee
        $login = $this->postJson('/api/mobile/v1/auth/login', [
            'email' => 'raka@giggsmobile.id',
            'password' => 'Password123#',
            'device_name' => 'Pixel 9',
            'device_platform' => 'android',
        ])->assertStatus(200)
          ->assertJsonPath('success', true)
          ->assertJsonPath('data.employee.employee_number', 'MOB-001');

        $token = $login->json('data.access_token');
        $this->assertStringStartsWith('giggs_mob_', $token);

        // 2. Profile /me
        $this->withToken($token)->getJson('/api/mobile/v1/me')
            ->assertStatus(200)
            ->assertJsonPath('data.employee.full_name', 'Raka Pratama');

        // 3. Anti-Fake GPS rejection
        $this->withToken($token)->postJson('/api/mobile/v1/attendance/clock', [
            'action' => 'clock_in',
            'latitude' => -6.2088,
            'longitude' => 106.8456,
            'is_mock_location' => true,
        ])->assertStatus(422);

        // 4. Out-of-geofence rejection
        $this->withToken($token)->postJson('/api/mobile/v1/attendance/clock', [
            'action' => 'clock_in',
            'latitude' => -6.9175,
            'longitude' => 107.6191,
        ])->assertStatus(422);

        // 5. Valid GPS Clock-In & Clock-Out
        $this->withToken($token)->postJson('/api/mobile/v1/attendance/clock', [
            'action' => 'clock_in',
            'latitude' => -6.20881,
            'longitude' => 106.84561,
        ])->assertStatus(201);

        $this->withToken($token)->postJson('/api/mobile/v1/attendance/clock', [
            'action' => 'clock_out',
            'latitude' => -6.20881,
            'longitude' => 106.84561,
        ])->assertStatus(201);

        // 6. Leave balances & submit leave
        $this->withToken($token)->getJson('/api/mobile/v1/leave/balances')
            ->assertStatus(200)
            ->assertJsonPath('data.0.remaining', 12);

        $leaveRes = $this->withToken($token)->postJson('/api/mobile/v1/leave/requests', [
            'leave_type_id' => $this->annualLeave->id,
            'start_date' => now()->addDays(5)->toDateString(),
            'end_date' => now()->addDays(6)->toDateString(),
            'reason' => 'Acara keluarga',
        ])->assertStatus(201);

        $leaveId = $leaveRes->json('data.id');

        // 7. Overtime & Reimbursement
        $this->withToken($token)->postJson('/api/mobile/v1/overtime', [
            'date' => now()->toDateString(),
            'hours' => 2,
            'is_holiday' => false,
            'reason' => 'Release hotfix',
        ])->assertStatus(201);

        $this->withToken($token)->postJson('/api/mobile/v1/reimbursements', [
            'category' => 'transport',
            'title' => 'Taksi Klien',
            'amount' => 125000,
            'expense_date' => now()->toDateString(),
        ])->assertStatus(201);

        // 8. Paid Payslip visible on Mobile
        $period = PayrollPeriod::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'company_id' => $this->company->id,
            'name' => 'Desember 2026',
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-31',
            'payment_date' => '2026-12-25',
            'status' => 'paid',
        ]);
        $payroll = Payroll::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'payroll_period_id' => $period->id,
            'employee_id' => $this->employee->id,
            'basic_salary' => 10000000,
            'gross_salary' => 10000000,
            'deductions_total' => 300000,
            'pph21_tax' => 200000,
            'take_home_pay' => 9500000,
            'status' => 'paid',
        ]);

        $this->withToken($token)->getJson('/api/mobile/v1/payslips')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data');

        $this->withToken($token)->getJson("/api/mobile/v1/payslips/{$payroll->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.take_home_pay', 9500000);

        // 9. Announcements
        CompanyAnnouncement::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'title' => 'Libur Akhir Tahun',
            'content' => 'Kantor tutup tanggal 31 Desember.',
            'category' => 'holiday',
            'published_at' => now()->toDateString(),
            'created_by_user_id' => $this->managerUser->id,
        ]);
        $this->withToken($token)->getJson('/api/mobile/v1/announcements')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data');

        // 10. Regular employee blocked from manager approvals
        $this->withToken($token)->getJson('/api/mobile/v1/approvals/pending')
            ->assertStatus(403);

        // 11. Manager login & approve employee leave
        $mgrLogin = $this->postJson('/api/mobile/v1/auth/login', [
            'email' => 'dina@giggsmobile.id',
            'password' => 'Password123#',
        ])->assertStatus(200);
        $mgrToken = $mgrLogin->json('data.access_token');

        $this->withToken($mgrToken)->getJson('/api/mobile/v1/approvals/pending')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data.leave_requests');

        $this->withToken($mgrToken)->postJson("/api/mobile/v1/approvals/leave/{$leaveId}", [
            'decision' => 'approved',
        ])->assertStatus(200)
          ->assertJsonPath('data.status', 'approved');

        // 12. Logout revokes token
        $this->withToken($token)->postJson('/api/mobile/v1/auth/logout')
            ->assertStatus(200);

        $this->withToken($token)->getJson('/api/mobile/v1/me')
            ->assertStatus(401);
    }

    public function test_mobile_api_developer_portal_page_loads(): void
    {
        $this->actingAs($this->managerUser)
            ->get(route('company.integrations.mobile-api'))
            ->assertStatus(200)
            ->assertSee('Giggs Mobile Apps API v1 (ESS)');
    }
}

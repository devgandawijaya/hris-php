<?php

namespace Tests\Feature;

use App\Models\AttendanceRecord;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Employee;
use App\Models\LeaveBalance;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Attendance\QrAttendanceService;
use App\Services\Contract\DigitalContractService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class Phase3CoreHrAndEssHardeningTest extends TestCase
{
    use RefreshDatabase;

    protected Tenant $tenant;
    protected Company $company;
    protected Branch $branch;
    protected User $owner;
    protected Employee $employee;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleAndPermissionSeeder::class);

        $this->tenant = Tenant::create(['name' => 'PT Presensi Aman', 'slug' => 'presensi-aman', 'status' => 'active']);
        $this->company = Company::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'name' => 'PT Presensi Aman',
            'email' => 'hr@presensi.test',
        ]);
        $this->branch = Branch::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'company_id' => $this->company->id,
            'name' => 'Kantor Pusat',
            'latitude' => -6.2088000,
            'longitude' => 106.8456000,
            'radius_meters' => 150,
        ]);
        $this->owner = User::create([
            'name' => 'HR Owner',
            'email' => 'owner@presensi.test',
            'password' => bcrypt('Secret123#'),
            'active_tenant_id' => $this->tenant->id,
        ]);
        $roleOwner = Role::withoutGlobalScopes()->where('slug', 'company-owner')->first();
        $this->owner->tenants()->attach($this->tenant->id, ['role_id' => $roleOwner?->id, 'is_owner' => true]);
        if ($roleOwner) {
            $this->owner->assignRole($roleOwner, $this->tenant->id);
        }

        $this->employee = Employee::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'company_id' => $this->company->id,
            'user_id' => $this->owner->id,
            'employee_number' => 'EMP-P3-001',
            'first_name' => 'Rina',
            'last_name' => 'Kartika',
            'email' => 'rina@presensi.test',
            'join_date' => '2025-01-01',
            'basic_salary' => 9000000,
            'bank_name' => 'BCA',
            'bank_account_number' => '111222333',
            'marital_status' => 'single',
            'status' => 'active',
        ]);
    }

    public function test_qr_attendance_supports_clock_out_blocks_third_scan_expired_qr_and_terminated_employee(): void
    {
        /** @var QrAttendanceService $qr */
        $qr = app(QrAttendanceService::class);
        $kiosk = $qr->generateOrRefreshKiosk($this->branch, 'Lobby');

        // 1. Clock in succeeds
        $in = $qr->recordQrAttendance($this->employee, $kiosk->current_qr_code, -6.2088100, 106.8456100);
        $this->assertTrue($in['success']);
        $this->assertEquals('clock_in', $in['action']);

        // 2. Clock out succeeds with clock_out_latitude/longitude persisted
        $out = $qr->recordQrAttendance($this->employee, $kiosk->current_qr_code, -6.2088100, 106.8456100);
        $this->assertTrue($out['success']);
        $this->assertEquals('clock_out', $out['action']);
        $record = AttendanceRecord::withoutGlobalScopes()->where('employee_id', $this->employee->id)->firstOrFail();
        $this->assertNotNull($record->clock_out_latitude);
        $this->assertNotNull($record->clock_out_longitude);

        // 3. Third scan MUST NOT overwrite clock_in
        $third = $qr->recordQrAttendance($this->employee, $kiosk->current_qr_code, -6.2088100, 106.8456100);
        $this->assertFalse($third['success']);
        $this->assertEquals($record->clock_in, $record->fresh()->clock_in);

        // 4. Expired QR token rejected
        $expiredQr = 'RIHRIS-KIOSK:' . $this->branch->id . ':' . $kiosk->secret_token . ':' . (time() - 600);
        $expired = $qr->recordQrAttendance($this->employee, $expiredQr, -6.2088100, 106.8456100);
        $this->assertFalse($expired['success']);

        // 5. Terminated employee cannot clock in
        $this->employee->update(['status' => 'terminated']);
        $term = $qr->recordQrAttendance($this->employee->fresh(), $kiosk->current_qr_code, -6.2088100, 106.8456100);
        $this->assertFalse($term['success']);
    }

    public function test_ess_profile_update_routes_sensitive_bank_and_marital_changes_to_hr_ticket(): void
    {
        $response = $this->actingAs($this->owner)->post('/ess/profile', [
            'phone' => '081234567899',
            'bank_name' => 'MANDIRI',
            'bank_account_number' => '999888777',
            'marital_status' => 'married',
        ]);

        $response->assertSessionHas('success');
        $fresh = $this->employee->fresh();

        // Phone updated directly, but bank & marital_status MUST remain unchanged until HR approves
        $this->assertEquals('081234567899', $fresh->phone);
        $this->assertEquals('BCA', $fresh->bank_name);
        $this->assertEquals('111222333', $fresh->bank_account_number);
        $this->assertEquals('single', $fresh->marital_status);

        // Helpdesk change request ticket created for HR verification
        $this->assertDatabaseHas('hr_helpdesk_tickets', [
            'employee_id' => $this->employee->id,
            'category' => 'data_update',
            'status' => 'open',
        ]);
    }

    public function test_leave_approval_blocks_insufficient_balance_and_digital_contract_escapes_xss(): void
    {
        $leaveType = LeaveType::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Cuti Tahunan',
            'code' => 'CT',
            'days_allowed' => 2,
            'is_paid' => true,
        ]);

        LeaveBalance::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'employee_id' => $this->employee->id,
            'leave_type_id' => $leaveType->id,
            'year' => (int) date('Y'),
            'total_allocated' => 2,
            'used' => 0,
            'remaining' => 2,
        ]);

        $leave = LeaveRequest::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'employee_id' => $this->employee->id,
            'leave_type_id' => $leaveType->id,
            'start_date' => now()->addDays(2)->toDateString(),
            'end_date' => now()->addDays(6)->toDateString(),
            'total_days' => 5,
            'reason' => 'Liburan panjang',
            'status' => 'pending',
        ]);

        $resp = $this->actingAs($this->owner)->post("/leave/{$leave->id}/approve");
        $resp->assertSessionHas('error');
        $this->assertEquals('pending', $leave->fresh()->status);

        // Digital contract XSS escape check
        $this->employee->update(['first_name' => '<script>alert(1)</script>Rina']);
        $contract = app(DigitalContractService::class)->draftContract($this->employee->fresh(), [
            'type' => 'pkwt',
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'monthly_wage' => 9000000,
        ]);
        $this->assertStringNotContainsString('<script>', $contract->contract_body);
        $this->assertStringContainsString('&lt;script&gt;', $contract->contract_body);
    }
}

<?php

namespace App\Http\Controllers\Api\Mobile\V1;

use App\Http\Controllers\Controller;
use App\Models\AppNotification;
use App\Models\CompanyAnnouncement;
use App\Models\Employee;
use App\Models\LeaveBalance;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\OvertimeRequest;
use App\Models\Payroll;
use App\Models\Reimbursement;
use App\Services\Compliance\OvertimeCalculator;
use App\Tenancy\TenantManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class MobileEssController extends Controller
{
    public function __construct(
        protected TenantManager $tenantManager
    ) {}

    // --- LEAVE ---

    public function leaveBalances(Request $request): JsonResponse
    {
        $employee = $this->requireEmployee($request);
        if ($employee instanceof JsonResponse) return $employee;

        $year = (int) $request->query('year', now()->format('Y'));
        $types = LeaveType::where('tenant_id', $employee->tenant_id)->get();
        $balances = LeaveBalance::where('tenant_id', $employee->tenant_id)
            ->where('employee_id', $employee->id)
            ->where('year', $year)
            ->get()
            ->keyBy('leave_type_id');

        $data = $types->map(function ($type) use ($balances, $year) {
            $b = $balances->get($type->id);
            $allocated = $b ? (int) $b->total_allocated : (int) $type->days_allowed;
            $used = $b ? (int) $b->used : 0;
            return [
                'leave_type_id' => $type->id,
                'code' => $type->code,
                'name' => $type->name,
                'is_paid' => (bool) $type->is_paid,
                'year' => $year,
                'total_allocated' => $allocated,
                'used' => $used,
                'remaining' => max(0, $allocated - $used),
            ];
        });

        return response()->json(['success' => true, 'data' => $data]);
    }

    public function leaveRequests(Request $request): JsonResponse
    {
        $employee = $this->requireEmployee($request);
        if ($employee instanceof JsonResponse) return $employee;

        $items = LeaveRequest::with('leaveType')
            ->where('tenant_id', $employee->tenant_id)
            ->where('employee_id', $employee->id)
            ->latest()
            ->paginate(20);

        return response()->json([
            'success' => true,
            'data' => $items->items(),
            'meta' => ['current_page' => $items->currentPage(), 'total' => $items->total()],
        ]);
    }

    public function storeLeave(Request $request): JsonResponse
    {
        $employee = $this->requireEmployee($request);
        if ($employee instanceof JsonResponse) return $employee;

        $validated = $request->validate([
            'leave_type_id' => 'required|integer',
            'start_date' => 'required|date',
            'end_date' => 'required|date|after_or_equal:start_date',
            'reason' => 'required|string|max:1000',
        ]);

        $leaveType = LeaveType::where('tenant_id', $employee->tenant_id)
            ->where('id', $validated['leave_type_id'])
            ->first();

        if (!$leaveType) {
            return response()->json(['success' => false, 'message' => 'Tipe cuti tidak ditemukan.'], 404);
        }

        $startTs = strtotime($validated['start_date']);
        $endTs = strtotime($validated['end_date']);
        $days = (int) round(($endTs - $startTs) / 86400) + 1;

        $hasOverlap = LeaveRequest::where('tenant_id', $employee->tenant_id)
            ->where('employee_id', $employee->id)
            ->whereIn('status', ['pending', 'approved'])
            ->where(function ($q) use ($validated) {
                $q->whereBetween('start_date', [$validated['start_date'], $validated['end_date']])
                  ->orWhereBetween('end_date', [$validated['start_date'], $validated['end_date']])
                  ->orWhere(function ($q2) use ($validated) {
                      $q2->where('start_date', '<=', $validated['start_date'])
                         ->where('end_date', '>=', $validated['end_date']);
                  });
            })
            ->exists();

        if ($hasOverlap) {
            return response()->json(['success' => false, 'message' => 'Tanggal cuti bertabrakan dengan pengajuan cuti lain.'], 422);
        }

        if ($leaveType->days_allowed > 0) {
            $usedDays = (int) LeaveRequest::where('tenant_id', $employee->tenant_id)
                ->where('employee_id', $employee->id)
                ->where('leave_type_id', $leaveType->id)
                ->whereIn('status', ['pending', 'approved'])
                ->whereYear('start_date', date('Y', $startTs))
                ->sum('total_days');

            if (($usedDays + $days) > $leaveType->days_allowed) {
                $remaining = max(0, $leaveType->days_allowed - $usedDays);
                return response()->json([
                    'success' => false,
                    'message' => "Saldo cuti {$leaveType->name} tidak mencukupi (sisa {$remaining} hari).",
                ], 422);
            }
        }

        $leave = LeaveRequest::create([
            'tenant_id' => $employee->tenant_id,
            'employee_id' => $employee->id,
            'leave_type_id' => $leaveType->id,
            'start_date' => $validated['start_date'],
            'end_date' => $validated['end_date'],
            'total_days' => $days,
            'reason' => $validated['reason'],
            'status' => 'pending',
        ]);

        try {
            app(\App\Services\Workflow\WorkflowEngineService::class)->initiateApproval($leave, 'leave');
        } catch (\Throwable $e) {
        }

        return response()->json([
            'success' => true,
            'message' => "Pengajuan cuti {$days} hari berhasil dikirim.",
            'data' => $leave->load('leaveType'),
        ], 201);
    }

    // --- OVERTIME ---

    public function overtimes(Request $request): JsonResponse
    {
        $employee = $this->requireEmployee($request);
        if ($employee instanceof JsonResponse) return $employee;

        $items = OvertimeRequest::where('tenant_id', $employee->tenant_id)
            ->where('employee_id', $employee->id)
            ->latest('date')
            ->paginate(20);

        return response()->json([
            'success' => true,
            'data' => $items->items(),
            'meta' => ['current_page' => $items->currentPage(), 'total' => $items->total()],
        ]);
    }

    public function storeOvertime(Request $request): JsonResponse
    {
        $employee = $this->requireEmployee($request);
        if ($employee instanceof JsonResponse) return $employee;

        $validated = $request->validate([
            'date' => 'required|date',
            'hours' => 'required|numeric|min:0.5|max:12',
            'is_holiday' => 'nullable|boolean',
            'reason' => 'required|string|max:500',
        ]);

        $isHoliday = $request->boolean('is_holiday');
        if (!$isHoliday && (float) $validated['hours'] > 4.0) {
            return response()->json([
                'success' => false,
                'message' => 'Durasi lembur hari kerja maksimal 4 jam/hari sesuai PP No. 35/2021.',
            ], 422);
        }

        $ot = OvertimeRequest::create([
            'tenant_id' => $employee->tenant_id,
            'employee_id' => $employee->id,
            'date' => $validated['date'],
            'hours' => $validated['hours'],
            'is_holiday' => $isHoliday,
            'reason' => $validated['reason'],
            'status' => 'pending',
        ]);

        try {
            app(\App\Services\Workflow\WorkflowEngineService::class)->initiateApproval($ot, 'overtime');
        } catch (\Throwable $e) {
        }

        return response()->json([
            'success' => true,
            'message' => 'Pengajuan lembur berhasil dikirim.',
            'data' => $ot,
        ], 201);
    }

    // --- REIMBURSEMENTS ---

    public function reimbursements(Request $request): JsonResponse
    {
        $employee = $this->requireEmployee($request);
        if ($employee instanceof JsonResponse) return $employee;

        $items = Reimbursement::where('tenant_id', $employee->tenant_id)
            ->where('employee_id', $employee->id)
            ->latest('expense_date')
            ->paginate(20);

        return response()->json([
            'success' => true,
            'data' => $items->items(),
            'meta' => ['current_page' => $items->currentPage(), 'total' => $items->total()],
        ]);
    }

    public function storeReimbursement(Request $request): JsonResponse
    {
        $employee = $this->requireEmployee($request);
        if ($employee instanceof JsonResponse) return $employee;

        $validated = $request->validate([
            'category' => 'required|in:medical,transport,meal,business_trip,operational,other',
            'title' => 'required|string|max:150',
            'description' => 'nullable|string|max:1000',
            'amount' => 'required|numeric|min:1000',
            'expense_date' => 'required|date|before_or_equal:today',
            'receipt' => 'nullable|file|max:5120|mimes:jpg,jpeg,png,pdf',
        ]);

        $receiptPath = null;
        if ($request->hasFile('receipt')) {
            $receiptPath = $request->file('receipt')->store("tenants/{$employee->tenant_id}/reimbursements", 'local');
        }

        $item = Reimbursement::create([
            'tenant_id' => $employee->tenant_id,
            'employee_id' => $employee->id,
            'category' => $validated['category'],
            'title' => $validated['title'],
            'description' => $validated['description'] ?? null,
            'amount' => $validated['amount'],
            'expense_date' => $validated['expense_date'],
            'receipt_path' => $receiptPath,
            'status' => 'pending',
        ]);

        try {
            app(\App\Services\Workflow\WorkflowEngineService::class)->initiateApproval($item, 'reimbursement');
        } catch (\Throwable $e) {
        }

        return response()->json([
            'success' => true,
            'message' => 'Klaim reimbursement berhasil diajukan.',
            'data' => $item,
        ], 201);
    }

    // --- PAYSLIPS ---

    public function payslips(Request $request): JsonResponse
    {
        $employee = $this->requireEmployee($request);
        if ($employee instanceof JsonResponse) return $employee;

        $payslips = Payroll::with('payrollPeriod')
            ->where('tenant_id', $employee->tenant_id)
            ->where('employee_id', $employee->id)
            ->whereHas('payrollPeriod', fn ($q) => $q->where('status', 'paid'))
            ->latest()
            ->paginate(12);

        $data = collect($payslips->items())->map(fn ($p) => [
            'id' => $p->id,
            'period_name' => $p->payrollPeriod?->name,
            'payment_date' => $p->payrollPeriod?->payment_date?->toDateString(),
            'gross_salary' => (float) $p->gross_salary,
            'deductions_total' => (float) $p->deductions_total,
            'pph21_tax' => (float) $p->pph21_tax,
            'take_home_pay' => (float) $p->take_home_pay,
            'status' => $p->status,
        ]);

        return response()->json([
            'success' => true,
            'data' => $data,
            'meta' => ['current_page' => $payslips->currentPage(), 'total' => $payslips->total()],
        ]);
    }

    public function showPayslip(Request $request, int $id): JsonResponse
    {
        $employee = $this->requireEmployee($request);
        if ($employee instanceof JsonResponse) return $employee;

        $payslip = Payroll::with('payrollPeriod')
            ->where('tenant_id', $employee->tenant_id)
            ->where('employee_id', $employee->id)
            ->whereHas('payrollPeriod', fn ($q) => $q->where('status', 'paid'))
            ->find($id);

        if (!$payslip) {
            return response()->json(['success' => false, 'message' => 'Slip gaji tidak ditemukan atau belum diterbitkan.'], 404);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'id' => $payslip->id,
                'period' => $payslip->payrollPeriod?->name,
                'payment_date' => $payslip->payrollPeriod?->payment_date?->toDateString(),
                'basic_salary' => (float) $payslip->basic_salary,
                'gross_salary' => (float) $payslip->gross_salary,
                'deductions_total' => (float) $payslip->deductions_total,
                'pph21_tax' => (float) $payslip->pph21_tax,
                'take_home_pay' => (float) $payslip->take_home_pay,
                'breakdown' => $payslip->breakdown,
            ],
        ]);
    }

    // --- ANNOUNCEMENTS & NOTIFICATIONS ---

    public function announcements(Request $request): JsonResponse
    {
        $tenant = $this->tenantManager->getTenant();
        /** @var Employee|null $employee */
        $employee = $request->attributes->get('mobile_employee');

        $items = CompanyAnnouncement::where('tenant_id', $tenant->id)
            ->where(function ($q) use ($employee) {
                $q->whereNull('target_department_id');
                if ($employee?->department_id) {
                    $q->orWhere('target_department_id', $employee->department_id);
                }
            })
            ->where(function ($q) {
                $q->whereNull('expires_at')->orWhere('expires_at', '>=', now()->toDateString());
            })
            ->orderByDesc('is_pinned')
            ->latest('published_at')
            ->paginate(15);

        return response()->json([
            'success' => true,
            'data' => $items->items(),
            'meta' => ['current_page' => $items->currentPage(), 'total' => $items->total()],
        ]);
    }

    public function notifications(Request $request): JsonResponse
    {
        $tenant = $this->tenantManager->getTenant();
        $user = $request->user();

        $items = AppNotification::where('tenant_id', $tenant->id)
            ->where('user_id', $user->id)
            ->latest()
            ->paginate(20);

        $unreadCount = AppNotification::where('tenant_id', $tenant->id)
            ->where('user_id', $user->id)
            ->where('is_read', false)
            ->count();

        return response()->json([
            'success' => true,
            'unread_count' => $unreadCount,
            'data' => $items->items(),
        ]);
    }

    public function markNotificationRead(Request $request, int $id): JsonResponse
    {
        $tenant = $this->tenantManager->getTenant();
        $notif = AppNotification::where('tenant_id', $tenant->id)
            ->where('user_id', $request->user()->id)
            ->find($id);

        if (!$notif) {
            return response()->json(['success' => false, 'message' => 'Notifikasi tidak ditemukan.'], 404);
        }

        $notif->update(['is_read' => true, 'read_at' => now()]);
        return response()->json(['success' => true, 'message' => 'Notifikasi ditandai telah dibaca.']);
    }

    public function markAllNotificationsRead(Request $request): JsonResponse
    {
        $tenant = $this->tenantManager->getTenant();
        AppNotification::where('tenant_id', $tenant->id)
            ->where('user_id', $request->user()->id)
            ->where('is_read', false)
            ->update(['is_read' => true, 'read_at' => now()]);

        return response()->json(['success' => true, 'message' => 'Seluruh notifikasi ditandai telah dibaca.']);
    }

    // --- MANAGER APPROVALS ---

    public function pendingApprovals(Request $request): JsonResponse
    {
        $tenant = $this->tenantManager->getTenant();
        $user = $request->user();

        if (!$user->hasManagementAccess($tenant->id)) {
            return response()->json(['success' => false, 'message' => 'Akses ditolak. Fitur ini khusus atasan/manajemen.'], 403);
        }

        $leaves = LeaveRequest::with(['employee:id,employee_number,first_name,last_name', 'leaveType:id,name'])
            ->where('tenant_id', $tenant->id)
            ->where('status', 'pending')
            ->latest()
            ->take(20)
            ->get();

        $overtimes = OvertimeRequest::with(['employee:id,employee_number,first_name,last_name'])
            ->where('tenant_id', $tenant->id)
            ->where('status', 'pending')
            ->latest()
            ->take(20)
            ->get();

        return response()->json([
            'success' => true,
            'data' => [
                'leave_requests' => $leaves,
                'overtime_requests' => $overtimes,
            ],
        ]);
    }

    public function decideLeave(Request $request, int $id): JsonResponse
    {
        $tenant = $this->tenantManager->getTenant();
        if (!$request->user()->hasManagementAccess($tenant->id)) {
            return response()->json(['success' => false, 'message' => 'Akses ditolak.'], 403);
        }

        $validated = $request->validate([
            'decision' => 'required|in:approved,rejected',
            'rejection_reason' => 'nullable|string|max:500',
        ]);

        return DB::transaction(function () use ($tenant, $id, $validated) {
            $leave = LeaveRequest::where('tenant_id', $tenant->id)->whereKey($id)->lockForUpdate()->first();
            if (!$leave) {
                return response()->json(['success' => false, 'message' => 'Pengajuan cuti tidak ditemukan.'], 404);
            }
            if ($leave->status !== 'pending') {
                return response()->json(['success' => false, 'message' => 'Pengajuan cuti sudah diproses sebelumnya.'], 422);
            }

            if ($validated['decision'] === 'approved') {
                $year = (int) date('Y', strtotime($leave->start_date));
                $balance = LeaveBalance::firstOrCreate(
                    [
                        'tenant_id' => $leave->tenant_id,
                        'employee_id' => $leave->employee_id,
                        'leave_type_id' => $leave->leave_type_id,
                        'year' => $year,
                    ],
                    [
                        'total_allocated' => (int) ($leave->leaveType?->days_allowed ?? 12),
                        'used' => 0,
                        'remaining' => (int) ($leave->leaveType?->days_allowed ?? 12),
                    ]
                );
                if ($balance->remaining < $leave->total_days) {
                    return response()->json(['success' => false, 'message' => 'Saldo cuti karyawan tidak mencukupi.'], 422);
                }
                $balance->used += $leave->total_days;
                $balance->remaining = max(0, $balance->total_allocated - $balance->used);
                $balance->save();
            }

            $leave->update(['status' => $validated['decision']]);

            return response()->json([
                'success' => true,
                'message' => 'Keputusan persetujuan cuti berhasil disimpan.',
                'data' => $leave->fresh(),
            ]);
        });
    }

    public function decideOvertime(Request $request, int $id): JsonResponse
    {
        $tenant = $this->tenantManager->getTenant();
        if (!$request->user()->hasManagementAccess($tenant->id)) {
            return response()->json(['success' => false, 'message' => 'Akses ditolak.'], 403);
        }

        $validated = $request->validate([
            'decision' => 'required|in:approved,rejected',
        ]);

        return DB::transaction(function () use ($tenant, $id, $validated) {
            $ot = OvertimeRequest::with('employee')->where('tenant_id', $tenant->id)->whereKey($id)->lockForUpdate()->first();
            if (!$ot) {
                return response()->json(['success' => false, 'message' => 'Pengajuan lembur tidak ditemukan.'], 404);
            }
            if ($ot->status !== 'pending') {
                return response()->json(['success' => false, 'message' => 'Pengajuan lembur sudah diproses sebelumnya.'], 422);
            }

            $update = ['status' => $validated['decision']];
            if ($validated['decision'] === 'approved' && $ot->employee) {
                $calc = app(OvertimeCalculator::class)->calculate((float) $ot->employee->basic_salary, (float) $ot->hours, (bool) $ot->is_holiday);
                $update['calculated_pay'] = $calc['overtime_pay'];
            }
            $ot->update($update);

            return response()->json([
                'success' => true,
                'message' => 'Keputusan persetujuan lembur berhasil disimpan.',
                'data' => $ot->fresh(),
            ]);
        });
    }

    protected function requireEmployee(Request $request): Employee|JsonResponse
    {
        $employee = $request->attributes->get('mobile_employee');
        if (!$employee) {
            return response()->json([
                'success' => false,
                'message' => 'Profil karyawan tidak ditemukan untuk akun ini.',
            ], 404);
        }
        return $employee;
    }
}

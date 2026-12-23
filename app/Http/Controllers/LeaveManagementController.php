<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\LeaveBalance;
use App\Tenancy\TenantManager;
use Illuminate\View\View;
use Illuminate\Http\RedirectResponse;

class LeaveManagementController extends Controller
{
    public function __construct(protected TenantManager $tenantManager) {}

    public function index(Request $request): View
    {
        $query = LeaveRequest::with(['employee.department', 'leaveType']);

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        $requests = $query->latest('start_date')->paginate(15)->withQueryString();
        $types = LeaveType::all();

        return view('company.leave.index', compact('requests', 'types'));
    }

    public function approve(int $id): RedirectResponse
    {
        $result = \Illuminate\Support\Facades\DB::transaction(function () use ($id) {
            $leave = LeaveRequest::with(['employee', 'leaveType'])->whereKey($id)->lockForUpdate()->firstOrFail();

            if ($leave->status !== 'pending') {
                return ['type' => 'warning', 'message' => 'Permohonan cuti ini sudah diproses sebelumnya.'];
            }

            $year = (int) date('Y', strtotime($leave->start_date));
            $balance = LeaveBalance::where('tenant_id', $leave->tenant_id)
                ->where('employee_id', $leave->employee_id)
                ->where('leave_type_id', $leave->leave_type_id)
                ->where('year', $year)
                ->lockForUpdate()
                ->first();

            if (!$balance) {
                $allocated = (int) ($leave->leaveType?->days_allowed ?? 12);
                $balance = LeaveBalance::create([
                    'tenant_id' => $leave->tenant_id,
                    'employee_id' => $leave->employee_id,
                    'leave_type_id' => $leave->leave_type_id,
                    'year' => $year,
                    'total_allocated' => $allocated,
                    'used' => 0,
                    'remaining' => $allocated,
                ]);
            }

            if ((int) $balance->remaining < (int) $leave->total_days) {
                return [
                    'type' => 'error',
                    'message' => "Saldo cuti karyawan {$leave->employee?->full_name} tidak mencukupi (sisa {$balance->remaining} hari, diajukan {$leave->total_days} hari).",
                ];
            }

            $leave->update(['status' => 'approved']);

            $balance->used += $leave->total_days;
            $balance->remaining = max(0, $balance->total_allocated - $balance->used);
            $balance->save();

            try {
                app(\App\Services\Integration\WebhookService::class)->dispatch($leave->tenant_id, 'leave.approved', [
                    'leave_request_id' => $leave->id,
                    'employee_id' => $leave->employee_id,
                    'start_date' => $leave->start_date,
                    'end_date' => $leave->end_date,
                    'total_days' => $leave->total_days,
                ]);
            } catch (\Throwable $e) {
            }

            return [
                'type' => 'success',
                'message' => "Permohonan cuti karyawan {$leave->employee?->full_name} ({$leave->total_days} hari) berhasil disetujui.",
            ];
        });

        return back()->with($result['type'], $result['message']);
    }

    public function reject(Request $request, int $id): RedirectResponse
    {
        $validated = $request->validate([
            'rejection_reason' => 'required|string|max:500',
        ]);

        $error = \Illuminate\Support\Facades\DB::transaction(function () use ($id, $validated) {
            $leave = LeaveRequest::whereKey($id)->lockForUpdate()->firstOrFail();

            if ($leave->status !== 'pending') {
                return 'Permohonan cuti ini sudah diproses sebelumnya.';
            }

            $updatedReason = trim(($leave->reason ? $leave->reason . "\n" : '') . '[Alasan Penolakan]: ' . $validated['rejection_reason']);

            $leave->update([
                'status' => 'rejected',
                'reason' => $updatedReason,
            ]);

            return null;
        });

        if ($error !== null) {
            return back()->with('warning', $error);
        }

        return back()->with('success', 'Permohonan cuti telah ditolak dan alasan penolakan telah dicatat.');
    }

    public function storeType(Request $request): RedirectResponse
    {
        $tenantId = $this->tenantManager->getActiveTenantId();

        $validated = $request->validate([
            'name' => 'required|string|max:100',
            'code' => 'required|string|max:50',
            'days_allowed' => 'required|integer|min:1|max:365',
            'is_paid' => 'nullable|boolean',
        ]);

        $validated['tenant_id'] = $tenantId;
        $validated['is_paid'] = $request->boolean('is_paid', true);

        LeaveType::create($validated);

        return back()->with('success', "Jenis cuti {$validated['name']} berhasil ditambahkan.");
    }

    public function deleteType(int $id): RedirectResponse
    {
        $type = LeaveType::findOrFail($id);
        if ($type->leaveRequests()->exists()) {
            return back()->with('error', 'Jenis cuti tidak dapat dihapus karena sudah memiliki riwayat pengajuan cuti.');
        }
        $type->delete();

        return back()->with('success', 'Jenis cuti berhasil dihapus.');
    }
}


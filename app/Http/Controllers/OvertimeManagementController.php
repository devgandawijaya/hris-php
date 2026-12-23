<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\OvertimeRequest;
use App\Services\Compliance\OvertimeCalculator;
use App\Tenancy\TenantManager;
use Illuminate\View\View;
use Illuminate\Http\RedirectResponse;

class OvertimeManagementController extends Controller
{
    public function __construct(
        protected TenantManager $tenantManager,
        protected OvertimeCalculator $overtimeCalculator
    ) {}

    public function index(Request $request): View
    {
        $query = OvertimeRequest::with(['employee.department', 'employee.position']);

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        $overtimes = $query->latest('date')->paginate(15)->withQueryString();

        return view('company.overtime.index', compact('overtimes'));
    }

    public function approve(int $id): RedirectResponse
    {
        $ot = OvertimeRequest::with(['employee.salaryComponents.salaryComponent'])->findOrFail($id);

        if ($ot->status !== 'pending') {
            return back()->with('warning', 'Permohonan lembur ini sudah diproses sebelumnya.');
        }

        // Calculate pay per PP 35/2021 (Gaji Pokok + Tunjangan Tetap)
        $basicSalary = (float) ($ot->employee?->basic_salary ?? 0);
        $fixedAllowances = 0.0;
        if ($ot->employee) {
            foreach ($ot->employee->salaryComponents()->where('is_active', true)->with('salaryComponent')->get() as $ec) {
                if ($ec->salaryComponent && $ec->salaryComponent->type === 'allowance' && $ec->salaryComponent->is_fixed) {
                    $fixedAllowances += (float) $ec->amount;
                }
            }
        }
        $baseWage = $basicSalary + $fixedAllowances;
        $calc = $this->overtimeCalculator->calculate($baseWage, (float) $ot->hours, (bool) $ot->is_holiday);

        $ot->update([
            'status' => 'approved',
            'calculated_pay' => $calc['overtime_pay'],
        ]);

        return back()->with('success', "Permohonan lembur {$ot->employee?->full_name} ({$ot->hours} jam) berhasil disetujui. Estimasi upah lembur PP 35/2021: Rp " . number_format($calc['overtime_pay'], 0, ',', '.'));
    }

    public function reject(int $id): RedirectResponse
    {
        return \Illuminate\Support\Facades\DB::transaction(function () use ($id) {
            $ot = OvertimeRequest::whereKey($id)->lockForUpdate()->firstOrFail();
            if ($ot->status !== 'pending') {
                return back()->with('warning', 'Permohonan lembur ini sudah diproses sebelumnya dan tidak dapat ditolak kembali.');
            }

            $ot->update(['status' => 'rejected']);

            return back()->with('success', 'Permohonan lembur telah ditolak.');
        });
    }
}


<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\AttendanceRecord;
use App\Models\AttendanceCorrection;
use App\Models\Department;
use App\Models\Employee;
use App\Tenancy\TenantManager;
use Illuminate\View\View;
use Illuminate\Http\RedirectResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AttendanceController extends Controller
{
    public function __construct(protected TenantManager $tenantManager) {}

    public function index(Request $request): View
    {
        $selectedDate = $request->input('date', now()->toDateString());

        $query = AttendanceRecord::with(['employee.department', 'employee.position'])
            ->where('date', $selectedDate);

        if ($request->filled('department_id')) {
            $deptId = $request->department_id;
            $query->whereHas('employee', function ($q) use ($deptId) {
                $q->where('department_id', $deptId);
            });
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        $records = $query->latest('clock_in')->paginate(15)->withQueryString();

        $departments = Department::all();

        // Calculate summary stats for selected date
        $allDayRecords = AttendanceRecord::where('date', $selectedDate)->get();
        $totalEmployees = Employee::where('status', 'active')->count();
        $presentCount = $allDayRecords->where('status', 'present')->count();
        $lateCount = $allDayRecords->where('status', 'late')->count();
        $absentCount = max(0, $totalEmployees - ($presentCount + $lateCount));

        return view('company.attendance.index', compact(
            'records',
            'departments',
            'selectedDate',
            'presentCount',
            'lateCount',
            'absentCount',
            'totalEmployees'
        ));
    }

    public function corrections(): View
    {
        $corrections = AttendanceCorrection::with('employee.department')
            ->latest('date')
            ->paginate(15);

        return view('company.attendance.corrections', compact('corrections'));
    }

    public function approveCorrection(int $id): RedirectResponse
    {
        $error = \Illuminate\Support\Facades\DB::transaction(function () use ($id) {
            $correction = AttendanceCorrection::whereKey($id)->lockForUpdate()->firstOrFail();

            if ($correction->status !== 'pending') {
                return 'Permohonan koreksi presensi ini sudah diproses sebelumnya.';
            }

            $record = AttendanceRecord::where('tenant_id', $correction->tenant_id)
                ->where('employee_id', $correction->employee_id)
                ->where('date', $correction->date)
                ->lockForUpdate()
                ->first();

            if (!$record) {
                $record = new AttendanceRecord([
                    'tenant_id' => $correction->tenant_id,
                    'employee_id' => $correction->employee_id,
                    'date' => $correction->date,
                ]);
            }

            if ($correction->corrected_clock_in) {
                $record->clock_in = $correction->corrected_clock_in;
            }
            if ($correction->corrected_clock_out) {
                $record->clock_out = $correction->corrected_clock_out;
            }

            // Recalculate late_minutes and work_hours using company late tolerance (including overnight shifts)
            if ($record->clock_in) {
                $lateTolerance = (int) (optional($correction->employee?->company?->settings)->late_tolerance_minutes ?? config('compliance.late_tolerance_minutes', 15));
                $baseStartSec = strtotime('08:30:00');
                $cutoffSec = $baseStartSec + ($lateTolerance * 60);
                $inSec = strtotime($record->clock_in);
                if ($inSec > $cutoffSec) {
                    $record->status = 'late';
                    $record->late_minutes = (int) round(($inSec - $baseStartSec) / 60);
                } else {
                    $record->status = 'present';
                    $record->late_minutes = 0;
                }
            } else {
                $record->status = 'present';
            }

            if ($record->clock_in && $record->clock_out) {
                $startSec = strtotime($record->clock_in);
                $endSec = strtotime($record->clock_out);
                if ($endSec < $startSec) {
                    $endSec += 86400;
                }
                $record->work_hours = round(($endSec - $startSec) / 3600, 2);
            }

            $record->save();

            $correction->update([
                'status' => 'approved',
                'reviewed_by' => auth()->id(),
                'reviewed_at' => now(),
            ]);

            return null;
        });

        if ($error !== null) {
            return back()->with('warning', $error);
        }

        return back()->with('success', 'Permohonan koreksi presensi berhasil disetujui dan data presensi telah diperbarui.');
    }

    public function rejectCorrection(Request $request, int $id): RedirectResponse
    {
        $validated = $request->validate([
            'rejection_reason' => 'required|string|max:500',
        ]);

        $error = \Illuminate\Support\Facades\DB::transaction(function () use ($id, $validated) {
            $correction = AttendanceCorrection::whereKey($id)->lockForUpdate()->firstOrFail();

            if ($correction->status !== 'pending') {
                return 'Permohonan koreksi presensi ini sudah diproses sebelumnya.';
            }

            $correction->update([
                'status' => 'rejected',
                'rejection_reason' => $validated['rejection_reason'],
                'reviewed_by' => auth()->id(),
                'reviewed_at' => now(),
            ]);

            return null;
        });

        if ($error !== null) {
            return back()->with('warning', $error);
        }

        return back()->with('success', 'Permohonan koreksi presensi telah ditolak.');
    }

    public function export(Request $request): StreamedResponse
    {
        $rawDate = $request->input('date', now()->toDateString());
        try {
            $date = \Carbon\Carbon::parse($rawDate)->toDateString();
        } catch (\Throwable) {
            $date = now()->toDateString();
        }

        $records = AttendanceRecord::with(['employee.department'])
            ->where('date', $date)
            ->get();

        $headers = [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => "attachment; filename=\"rekap_presensi_{$date}.csv\"",
        ];

        $statusLabels = [
            'present' => 'Hadir',
            'late' => 'Terlambat',
            'leave' => 'Cuti',
            'absent' => 'Alpa',
            'sick' => 'Sakit',
        ];

        return response()->stream(function () use ($records, $statusLabels) {
            $handle = fopen('php://output', 'w');
            fputcsv($handle, ['NIK Karyawan', 'Nama Lengkap', 'Departemen', 'Tanggal', 'Clock In', 'Clock Out', 'Status', 'Menit Terlambat', 'Jam Kerja']);

            foreach ($records as $r) {
                fputcsv($handle, \App\Support\CsvSanitizer::row([
                    $r->employee?->employee_number,
                    $r->employee?->full_name,
                    $r->employee?->department?->name ?? '-',
                    $r->date->format('Y-m-d'),
                    $r->clock_in ?? '-',
                    $r->clock_out ?? '-',
                    $statusLabels[$r->status] ?? $r->status,
                    $r->late_minutes,
                    $r->work_hours,
                ]));
            }

            fclose($handle);
        }, 200, $headers);
    }
}


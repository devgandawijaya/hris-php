<?php

namespace App\Http\Controllers\Api\Mobile\V1;

use App\Http\Controllers\Controller;
use App\Models\AttendanceCorrection;
use App\Models\AttendanceRecord;
use App\Models\Branch;
use App\Models\Employee;
use App\Services\Attendance\QrAttendanceService;
use App\Tenancy\TenantManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class MobileAttendanceController extends Controller
{
    public function __construct(
        protected TenantManager $tenantManager,
        protected QrAttendanceService $qrAttendanceService
    ) {}

    public function today(Request $request): JsonResponse
    {
        $employee = $this->requireEmployee($request);
        if ($employee instanceof JsonResponse) {
            return $employee;
        }

        $record = AttendanceRecord::where('tenant_id', $employee->tenant_id)
            ->where('employee_id', $employee->id)
            ->where('date', now()->toDateString())
            ->first();

        return response()->json([
            'success' => true,
            'date' => now()->toDateString(),
            'data' => $record,
        ]);
    }

    public function history(Request $request): JsonResponse
    {
        $employee = $this->requireEmployee($request);
        if ($employee instanceof JsonResponse) {
            return $employee;
        }

        $month = (int) $request->query('month', now()->format('n'));
        $year = (int) $request->query('year', now()->format('Y'));

        $records = AttendanceRecord::where('tenant_id', $employee->tenant_id)
            ->where('employee_id', $employee->id)
            ->whereMonth('date', $month)
            ->whereYear('date', $year)
            ->orderByDesc('date')
            ->get();

        return response()->json([
            'success' => true,
            'period' => sprintf('%04d-%02d', $year, $month),
            'count' => $records->count(),
            'data' => $records,
        ]);
    }

    /**
     * Mobile GPS Geofence + Selfie Clock-In / Clock-Out with Anti-Fake GPS detection.
     */
    public function clock(Request $request): JsonResponse
    {
        $employee = $this->requireEmployee($request);
        if ($employee instanceof JsonResponse) {
            return $employee;
        }

        $validated = $request->validate([
            'action' => 'required|in:clock_in,clock_out',
            'latitude' => 'required|numeric|between:-90,90',
            'longitude' => 'required|numeric|between:-180,180',
            'is_mock_location' => 'nullable|boolean',
            'selfie' => 'nullable|image|max:4096',
            'notes' => 'nullable|string|max:500',
        ]);

        if ($request->boolean('is_mock_location')) {
            return response()->json([
                'success' => false,
                'message' => 'Presensi ditolak: Sistem mendeteksi penggunaan Fake GPS / Mock Location pada perangkat Anda.',
            ], 422);
        }

        // Validate against active company branches geofence if any branch has GPS configured
        $branches = Branch::where('tenant_id', $employee->tenant_id)
            ->whereNotNull('latitude')
            ->whereNotNull('longitude')
            ->get();

        if ($branches->isNotEmpty()) {
            $withinGeofence = false;
            $nearestMeters = null;
            foreach ($branches as $branch) {
                $dist = $this->haversineMeters(
                    (float) $validated['latitude'],
                    (float) $validated['longitude'],
                    (float) $branch->latitude,
                    (float) $branch->longitude
                );
                $allowed = ($branch->radius_meters ?: 100) + 50;
                if ($nearestMeters === null || $dist < $nearestMeters) {
                    $nearestMeters = $dist;
                }
                if ($dist <= $allowed) {
                    $withinGeofence = true;
                    break;
                }
            }

            if (!$withinGeofence) {
                return response()->json([
                    'success' => false,
                    'message' => "Posisi Anda berada di luar radius geofence kantor (jarak terdekat {$nearestMeters}m).",
                ], 422);
            }
        }

        $photoPath = null;
        if ($request->hasFile('selfie')) {
            $photoPath = $request->file('selfie')->store("tenants/{$employee->tenant_id}/attendance-selfies", 'local');
        }

        $result = DB::transaction(function () use ($employee, $validated, $photoPath) {
            $today = now()->toDateString();
            $nowTime = now()->toTimeString();

            $record = AttendanceRecord::where('tenant_id', $employee->tenant_id)
                ->where('employee_id', $employee->id)
                ->where('date', $today)
                ->lockForUpdate()
                ->first();

            if ($validated['action'] === 'clock_in') {
                if ($record && $record->clock_in) {
                    return ['error' => 'Anda sudah melakukan presensi masuk hari ini.', 'status' => 422];
                }

                $record = $record ?? new AttendanceRecord([
                    'tenant_id' => $employee->tenant_id,
                    'employee_id' => $employee->id,
                    'date' => $today,
                ]);

                $lateTolerance = (int) (optional($employee->company?->settings)->late_tolerance_minutes ?? config('compliance.late_tolerance_minutes', 15));
                $baseStartSec = strtotime('08:30:00');
                $cutoffSec = $baseStartSec + ($lateTolerance * 60);
                $inSec = strtotime($nowTime);

                $record->clock_in = $nowTime;
                $record->clock_in_latitude = $validated['latitude'];
                $record->clock_in_longitude = $validated['longitude'];
                if ($photoPath) {
                    $record->clock_in_photo = $photoPath;
                }
                $record->status = $inSec > $cutoffSec ? 'late' : 'present';
                $record->late_minutes = $inSec > $cutoffSec ? (int) round(($inSec - $baseStartSec) / 60) : 0;
                $record->notes = $validated['notes'] ?? 'Clock-in via Giggs Mobile App';
                $record->save();

                return ['record' => $record, 'message' => "Presensi masuk berhasil dicatat pukul {$nowTime}."];
            }

            if (!$record || !$record->clock_in) {
                return ['error' => 'Anda belum melakukan presensi masuk hari ini.', 'status' => 422];
            }
            if ($record->clock_out) {
                return ['error' => 'Anda sudah melakukan presensi pulang hari ini.', 'status' => 422];
            }

            $startSec = strtotime($record->clock_in);
            $endSec = strtotime($nowTime);
            if ($endSec < $startSec) {
                $endSec += 86400;
            }

            $record->clock_out = $nowTime;
            $record->clock_out_latitude = $validated['latitude'];
            $record->clock_out_longitude = $validated['longitude'];
            $record->work_hours = round(($endSec - $startSec) / 3600, 2);
            if (!empty($validated['notes'])) {
                $record->notes = $validated['notes'];
            }
            $record->save();

            return ['record' => $record, 'message' => "Presensi pulang berhasil dicatat pukul {$nowTime} ({$record->work_hours} jam kerja)."];
        });

        if (isset($result['error'])) {
            return response()->json(['success' => false, 'message' => $result['error']], $result['status']);
        }

        return response()->json([
            'success' => true,
            'message' => $result['message'],
            'data' => $result['record'],
        ], 201);
    }

    public function qrScan(Request $request): JsonResponse
    {
        $employee = $this->requireEmployee($request);
        if ($employee instanceof JsonResponse) {
            return $employee;
        }

        $validated = $request->validate([
            'qr_code' => 'required|string|max:255',
            'latitude' => 'required|numeric|between:-90,90',
            'longitude' => 'required|numeric|between:-180,180',
        ]);

        $res = $this->qrAttendanceService->recordQrAttendance(
            $employee,
            $validated['qr_code'],
            (float) $validated['latitude'],
            (float) $validated['longitude']
        );

        return response()->json($res, $res['success'] ? 200 : 422);
    }

    public function corrections(Request $request): JsonResponse
    {
        $employee = $this->requireEmployee($request);
        if ($employee instanceof JsonResponse) {
            return $employee;
        }

        $corrections = AttendanceCorrection::where('tenant_id', $employee->tenant_id)
            ->where('employee_id', $employee->id)
            ->latest('date')
            ->paginate(20);

        return response()->json([
            'success' => true,
            'data' => $corrections->items(),
            'meta' => [
                'current_page' => $corrections->currentPage(),
                'total' => $corrections->total(),
            ],
        ]);
    }

    public function storeCorrection(Request $request): JsonResponse
    {
        $employee = $this->requireEmployee($request);
        if ($employee instanceof JsonResponse) {
            return $employee;
        }

        $validated = $request->validate([
            'date' => 'required|date|before_or_equal:today',
            'corrected_clock_in' => 'nullable|date_format:H:i',
            'corrected_clock_out' => 'nullable|date_format:H:i',
            'reason' => 'required|string|max:500',
        ]);

        if (empty($validated['corrected_clock_in']) && empty($validated['corrected_clock_out'])) {
            return response()->json([
                'success' => false,
                'message' => 'Minimal jam masuk atau jam pulang koreksi harus diisi.',
            ], 422);
        }

        $correction = AttendanceCorrection::create([
            'tenant_id' => $employee->tenant_id,
            'employee_id' => $employee->id,
            'date' => $validated['date'],
            'corrected_clock_in' => $validated['corrected_clock_in'] ?? null,
            'corrected_clock_out' => $validated['corrected_clock_out'] ?? null,
            'reason' => $validated['reason'],
            'status' => 'pending',
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Pengajuan koreksi presensi berhasil dikirim.',
            'data' => $correction,
        ], 201);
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

    protected function haversineMeters(float $lat1, float $lon1, float $lat2, float $lon2): int
    {
        $earthRadius = 6371000;
        $dLat = deg2rad($lat2 - $lat1);
        $dLon = deg2rad($lon2 - $lon1);
        $a = sin($dLat / 2) * sin($dLat / 2) +
             cos(deg2rad($lat1)) * cos(deg2rad($lat2)) *
             sin($dLon / 2) * sin($dLon / 2);
        return (int) round($earthRadius * (2 * atan2(sqrt($a), sqrt(1 - $a))));
    }
}

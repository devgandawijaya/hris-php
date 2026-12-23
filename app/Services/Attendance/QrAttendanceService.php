<?php

namespace App\Services\Attendance;

use App\Models\AttendanceRecord;
use App\Models\Branch;
use App\Models\BranchQrKiosk;
use App\Models\Employee;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class QrAttendanceService
{
    public const QR_TOKEN_TTL_SECONDS = 300; // 5 minutes validity window

    /**
     * Create or refresh QR code for a branch kiosk.
     */
    public function generateOrRefreshKiosk(Branch $branch, string $kioskName = 'Kios Utama'): BranchQrKiosk
    {
        $token = Str::random(32);
        $qrPayload = 'GIGGS-KIOSK:' . $branch->id . ':' . $token . ':' . time();

        return BranchQrKiosk::updateOrCreate(
            [
                'tenant_id' => $branch->tenant_id,
                'branch_id' => $branch->id,
                'kiosk_name' => $kioskName,
            ],
            [
                'secret_token' => $token,
                'current_qr_code' => $qrPayload,
                'qr_refreshed_at' => now(),
                'is_active' => true,
            ]
        );
    }

    /**
     * Verify QR scan and record employee touchless attendance.
     */
    public function recordQrAttendance(
        Employee $employee,
        string $qrCode,
        float $latitude,
        float $longitude
    ): array {
        if ($employee->status !== 'active') {
            return [
                'success' => false,
                'message' => 'Presensi tidak dapat dicatat karena status kepegawaian Anda saat ini tidak aktif.',
            ];
        }

        // Parse payload format: GIGGS-KIOSK:{branch_id}:{token}:{timestamp}
        $parts = explode(':', $qrCode);
        if (count($parts) < 4 || $parts[0] !== 'GIGGS-KIOSK') {
            return [
                'success' => false,
                'message' => 'Format QR Code tidak valid atau bukan QR Kios resmi Giggs.',
            ];
        }

        $branchId = (int) $parts[1];
        $token = $parts[2];
        $qrTimestamp = (int) $parts[3];

        // Enforce QR token expiry to prevent replay of photographed QR codes
        if ($qrTimestamp <= 0 || abs(time() - $qrTimestamp) > self::QR_TOKEN_TTL_SECONDS) {
            return [
                'success' => false,
                'message' => 'QR Code Kios telah kedaluwarsa. Silakan pindai ulang QR terbaru pada layar kios kantor.',
            ];
        }

        $kiosk = BranchQrKiosk::with('branch')
            ->where('tenant_id', $employee->tenant_id)
            ->where('branch_id', $branchId)
            ->where('secret_token', $token)
            ->where('is_active', true)
            ->first();

        if (!$kiosk || !$kiosk->branch) {
            return [
                'success' => false,
                'message' => 'QR Code Kios telah kedaluwarsa atau tidak terdaftar pada cabang ini.',
            ];
        }

        if ($kiosk->qr_refreshed_at && $kiosk->qr_refreshed_at->diffInSeconds(now()) > self::QR_TOKEN_TTL_SECONDS) {
            return [
                'success' => false,
                'message' => 'Token QR Kios telah melewati batas waktu berlaku. Mohon muat ulang layar kios terlebih dahulu.',
            ];
        }

        $branch = $kiosk->branch;

        // Verify distance against branch GPS geofence
        $distanceMeters = $this->calculateDistance(
            $latitude,
            $longitude,
            (float) $branch->latitude,
            (float) $branch->longitude
        );

        $allowedRadius = $branch->radius_meters ?: 100;
        if ($distanceMeters > ($allowedRadius + 50)) { // 50m tolerance for GPS jitter
            return [
                'success' => false,
                'message' => "Posisi Anda berada di luar radius kantor ({$distanceMeters}m dari lokasi cabang, batas: {$allowedRadius}m).",
            ];
        }

        return DB::transaction(function () use ($employee, $branch, $latitude, $longitude) {
            $today = now()->toDateString();
            $record = AttendanceRecord::where('tenant_id', $employee->tenant_id)
                ->where('employee_id', $employee->id)
                ->where('date', $today)
                ->lockForUpdate()
                ->first();

            $nowTime = now()->toTimeString();

            if ($record && $record->clock_in && $record->clock_out) {
                return [
                    'success' => false,
                    'message' => 'Presensi masuk dan pulang Anda hari ini sudah lengkap tercatat.',
                ];
            }

            if ($record && $record->clock_in && !$record->clock_out) {
                // Clock Out (with overnight shift duration handling)
                $startSec = strtotime($record->clock_in);
                $endSec = strtotime($nowTime);
                if ($endSec < $startSec) {
                    $endSec += 86400;
                }
                $workHours = round(($endSec - $startSec) / 3600, 2);

                $record->clock_out = $nowTime;
                $record->clock_out_latitude = $latitude;
                $record->clock_out_longitude = $longitude;
                $record->work_hours = $workHours;
                $record->save();

                return [
                    'success' => true,
                    'action' => 'clock_out',
                    'message' => "Presensi pulang via QR Kios berhasil dicatat pada pukul {$nowTime} ({$workHours} jam kerja).",
                    'time' => now()->format('H:i:s'),
                    'branch' => $branch->name,
                    'record' => $record,
                ];
            }

            // Clock In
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
            $record->clock_in_latitude = $latitude;
            $record->clock_in_longitude = $longitude;
            $record->status = $inSec > $cutoffSec ? 'late' : 'present';
            $record->late_minutes = $inSec > $cutoffSec
                ? (int) round(($inSec - $baseStartSec) / 60)
                : 0;
            $record->save();

            return [
                'success' => true,
                'action' => 'clock_in',
                'message' => "Presensi masuk via QR Kios berhasil dicatat pada pukul {$nowTime}.",
                'time' => now()->format('H:i:s'),
                'branch' => $branch->name,
                'record' => $record,
            ];
        });
    }

    /**
     * Haversine distance in meters.
     */
    protected function calculateDistance(float $lat1, float $lon1, float $lat2, float $lon2): int
    {
        $earthRadius = 6371000;
        $dLat = deg2rad($lat2 - $lat1);
        $dLon = deg2rad($lon2 - $lon1);

        $a = sin($dLat / 2) * sin($dLat / 2) +
             cos(deg2rad($lat1)) * cos(deg2rad($lat2)) *
             sin($dLon / 2) * sin($dLon / 2);

        $c = 2 * atan2(sqrt($a), sqrt(1 - $a));

        return (int) round($earthRadius * $c);
    }
}

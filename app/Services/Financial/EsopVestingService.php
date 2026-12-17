<?php

namespace App\Services\Financial;

use App\Models\EsopGrant;
use App\Models\Employee;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Illuminate\Support\Str;

class EsopVestingService
{
    /**
     * Create a new ESOP / RSU Grant for an employee.
     */
    public function issueGrant(
        Employee $employee,
        int $totalShares,
        float $strikePrice,
        float $fairMarketValue,
        Carbon|string $grantDate,
        int $vestingYears = 4,
        int $cliffMonths = 12
    ): EsopGrant {
        if ($totalShares <= 0) {
            throw new InvalidArgumentException('Jumlah lembar saham yang diberikan harus lebih dari 0.');
        }

        if ($vestingYears <= 0) {
            throw new InvalidArgumentException('Durasi jadwal vesting minimal 1 tahun.');
        }

        if ($cliffMonths < 0 || $cliffMonths > ($vestingYears * 12)) {
            throw new InvalidArgumentException('Durasi cliff tidak boleh melebihi total durasi vesting.');
        }

        $grantNumber = 'ESOP-' . date('Y') . '-' . strtoupper(Str::random(6));

        return EsopGrant::create([
            'tenant_id' => $employee->tenant_id,
            'company_id' => $employee->company_id,
            'employee_id' => $employee->id,
            'grant_number' => $grantNumber,
            'grant_date' => Carbon::parse($grantDate)->toDateString(),
            'total_shares_granted' => $totalShares,
            'vesting_schedule_years' => $vestingYears,
            'cliff_months' => $cliffMonths,
            'strike_price_per_share' => $strikePrice,
            'vested_shares_count' => 0,
            'exercised_shares_count' => 0,
            'fair_market_value' => $fairMarketValue,
            'status' => 'active',
        ]);
    }

    /**
     * Recompute vested shares based on elapsed months since grant date.
     * Standard Indonesian startup/corporate policy: 4 years (48 months) with 12 months cliff.
     */
    public function updateVestingProgress(EsopGrant $grant, Carbon|string|null $asOfDate = null): EsopGrant
    {
        if (in_array($grant->status, ['cancelled', 'forfeited'], true)) {
            throw new InvalidArgumentException('Hibah saham ESOP yang telah dibatalkan tidak dapat diperbarui progres vesting-nya.');
        }

        $asOf = $asOfDate ? Carbon::parse($asOfDate)->startOfDay() : Carbon::today();
        $grantDate = Carbon::parse($grant->grant_date)->startOfDay();

        if ($asOf->lessThan($grantDate)) {
            $grant->vested_shares_count = 0;
            $grant->save();
            return $grant;
        }

        $elapsedMonths = (int) floor($grantDate->diffInMonths($asOf));
        $totalMonths = max(1, (int) $grant->vesting_schedule_years * 12);

        if ($elapsedMonths < $grant->cliff_months) {
            // Before cliff: 0 vested
            $vestedShares = 0;
        } elseif ($elapsedMonths >= $totalMonths) {
            // Reached or exceeded full vesting schedule
            $vestedShares = $grant->total_shares_granted;
        } else {
            // Linear monthly vesting after cliff
            $ratio = $elapsedMonths / $totalMonths;
            $vestedShares = (int) floor($grant->total_shares_granted * $ratio);
        }

        $grant->vested_shares_count = $vestedShares;

        if ($grant->vested_shares_count >= $grant->total_shares_granted && $grant->status !== 'exercised') {
            $grant->status = 'fully_vested';
        }

        $grant->save();

        return $grant;
    }

    /**
     * Exercise vested options atomically with pessimistic locking.
     */
    public function exerciseOptions(EsopGrant $grant, int $sharesToExercise): array
    {
        if ($sharesToExercise <= 0) {
            throw new InvalidArgumentException('Jumlah saham yang akan dieksekusi harus lebih dari 0.');
        }

        return DB::transaction(function () use ($grant, $sharesToExercise) {
            /** @var EsopGrant $lockedGrant */
            $lockedGrant = EsopGrant::withoutGlobalScopes()
                ->whereKey($grant->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (in_array($lockedGrant->status, ['cancelled', 'forfeited'], true)) {
                throw new InvalidArgumentException('Hibah saham ESOP yang telah dibatalkan tidak dapat dieksekusi.');
            }

            $availableToExercise = $lockedGrant->vested_shares_count - $lockedGrant->exercised_shares_count;

            if ($sharesToExercise > $availableToExercise) {
                throw new InvalidArgumentException(
                    sprintf('Tidak dapat mengeksekusi %d lembar saham. Saat ini hanya tersedia %d lembar saham yang sudah vesting.',
                        $sharesToExercise,
                        $availableToExercise
                    )
                );
            }

            $lockedGrant->exercised_shares_count += $sharesToExercise;

            if ($lockedGrant->exercised_shares_count >= $lockedGrant->total_shares_granted) {
                $lockedGrant->status = 'exercised';
            }

            $lockedGrant->save();
            $grant->refresh();

            $totalExerciseCost = round($sharesToExercise * (float) $lockedGrant->strike_price_per_share, 2);
            $totalFairValue = round($sharesToExercise * (float) $lockedGrant->fair_market_value, 2);
            $intrinsicGain = round($totalFairValue - $totalExerciseCost, 2);

            return [
                'grant_id' => $lockedGrant->id,
                'shares_exercised' => $sharesToExercise,
                'strike_price_per_share' => (float) $lockedGrant->strike_price_per_share,
                'total_exercise_cost' => $totalExerciseCost,
                'fair_market_value_per_share' => (float) $lockedGrant->fair_market_value,
                'total_fair_value' => $totalFairValue,
                'intrinsic_gain' => $intrinsicGain,
                'remaining_exercisable_shares' => $lockedGrant->vested_shares_count - $lockedGrant->exercised_shares_count,
                'grant_status' => $lockedGrant->status,
            ];
        });
    }
}

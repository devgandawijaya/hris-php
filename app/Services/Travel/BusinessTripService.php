<?php

namespace App\Services\Travel;

use App\Models\BusinessTripAdvance;
use App\Models\BusinessTripExpense;
use App\Models\BusinessTripOrder;
use App\Models\BusinessTripSettlement;
use App\Models\Company;
use App\Models\Employee;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class BusinessTripService
{
    /**
     * Generate an official Indonesian corporate SPPD sequence number.
     * Format: SPPD/{YEAR}/{MONTH_ROMAN}/{SEQUENCE}
     */
    public function generateSppdNumber(Company $company): string
    {
        $year = date('Y');
        $month = (int) date('n');
        $romanMonths = [
            1 => 'I', 2 => 'II', 3 => 'III', 4 => 'IV', 5 => 'V', 6 => 'VI',
            7 => 'VII', 8 => 'VIII', 9 => 'IX', 10 => 'X', 11 => 'XI', 12 => 'XII'
        ];
        $roman = $romanMonths[$month] ?? 'I';

        $countThisMonth = BusinessTripOrder::where('company_id', $company->id)
            ->whereYear('created_at', $year)
            ->whereMonth('created_at', $month)
            ->count() + 1;

        $sequence = str_pad((string) $countThisMonth, 3, '0', STR_PAD_LEFT);

        return "SPPD/{$year}/{$roman}/{$sequence}";
    }

    /**
     * Create a new SPPD order.
     */
    public function createTripOrder(Employee $employee, array $data): BusinessTripOrder
    {
        $departure = Carbon::parse($data['departure_date']);
        $return = Carbon::parse($data['return_date']);
        $days = max(1, $departure->diffInDays($return) + 1);

        $perDiem = isset($data['per_diem_daily_rate']) ? (float) $data['per_diem_daily_rate'] : 250000.00;
        $budget = isset($data['estimated_budget']) && (float) $data['estimated_budget'] > 0
            ? (float) $data['estimated_budget']
            : ($perDiem * $days) + 1500000.00; // default estimated buffer for transport/hotel

        $order = new BusinessTripOrder();
        $order->tenant_id = $employee->tenant_id;
        $order->company_id = $employee->company_id;
        $order->employee_id = $employee->id;
        $order->sppd_number = $this->generateSppdNumber($employee->company);
        $order->purpose = trim($data['purpose']);
        $order->origin_city = trim($data['origin_city'] ?? 'Jakarta');
        $order->destination_city = trim($data['destination_city']);
        $order->departure_date = $departure->toDateString();
        $order->return_date = $return->toDateString();
        $order->duration_days = $days;
        $order->transport_type = $data['transport_type'] ?? 'flight';
        $order->lodging_needed = $data['lodging_needed'] ?? true;
        $order->per_diem_daily_rate = $perDiem;
        $order->estimated_budget = $budget;
        $order->status = 'submitted';
        $order->notes = $data['notes'] ?? null;
        $order->save();

        // If requested cash advance upfront
        if (!empty($data['advance_requested']) && (float) $data['advance_requested'] > 0) {
            BusinessTripAdvance::create([
                'tenant_id' => $employee->tenant_id,
                'business_trip_order_id' => $order->id,
                'amount_requested' => (float) $data['advance_requested'],
                'amount_approved' => 0.00,
                'status' => 'pending',
            ]);
        }

        return $order;
    }

    /**
     * Approve or reject SPPD by authorized manager.
     */
    public function processApproval(BusinessTripOrder $order, User $approver, bool $approved, ?string $reason = null): BusinessTripOrder
    {
        return DB::transaction(function () use ($order, $approver, $approved, $reason) {
            /** @var BusinessTripOrder $lockedOrder */
            $lockedOrder = BusinessTripOrder::withoutGlobalScopes()
                ->whereKey($order->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedOrder->status !== 'submitted') {
                throw new InvalidArgumentException('Hanya pengajuan SPPD berstatus diajukan yang dapat disetujui atau ditolak.');
            }

            if ($approved) {
                $lockedOrder->status = 'approved';
                $lockedOrder->approved_by = $approver->id;
                $lockedOrder->approved_at = now();
                $lockedOrder->rejection_reason = null;

                foreach ($lockedOrder->advances()->lockForUpdate()->get() as $advance) {
                    if ($advance->status === 'pending') {
                        $advance->amount_approved = $advance->amount_requested;
                        $advance->status = 'approved';
                        $advance->save();
                    }
                }
            } else {
                $lockedOrder->status = 'rejected';
                $lockedOrder->approved_by = $approver->id;
                $lockedOrder->approved_at = now();
                $lockedOrder->rejection_reason = $reason ?? 'Tidak disetujui atasan.';

                $lockedOrder->advances()
                    ->where('status', 'pending')
                    ->update(['status' => 'rejected']);
            }

            $lockedOrder->save();
            $order->refresh();
            return $order;
        });
    }

    /**
     * Disburse cash advance by finance.
     */
    public function disburseAdvance(BusinessTripAdvance $advance, User $financeUser, ?string $transferRef = null): BusinessTripAdvance
    {
        return DB::transaction(function () use ($advance, $financeUser, $transferRef) {
            /** @var BusinessTripAdvance $lockedAdvance */
            $lockedAdvance = BusinessTripAdvance::withoutGlobalScopes()
                ->whereKey($advance->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedAdvance->status !== 'approved') {
                throw new InvalidArgumentException('Uang muka perjalanan dinas hanya dapat dicairkan jika sudah berstatus disetujui dan belum dicairkan.');
            }

            $lockedAdvance->status = 'disbursed';
            $lockedAdvance->transfer_reference = $transferRef ?? 'TRF-' . strtoupper(bin2hex(random_bytes(4)));
            $lockedAdvance->disbursed_at = now();
            $lockedAdvance->disbursed_by = $financeUser->id;
            $lockedAdvance->save();

            $tripOrder = BusinessTripOrder::withoutGlobalScopes()
                ->whereKey($lockedAdvance->business_trip_order_id)
                ->lockForUpdate()
                ->first();

            if ($tripOrder && $tripOrder->status === 'approved') {
                $tripOrder->status = 'ongoing';
                $tripOrder->save();
            }

            $advance->refresh();
            return $advance;
        });
    }

    /**
     * Add verified expense line item.
     */
    public function addExpense(BusinessTripOrder $order, array $data): BusinessTripExpense
    {
        if (in_array($order->status, ['rejected', 'completed'], true)) {
            throw new InvalidArgumentException('Biaya perjalanan tidak dapat ditambahkan pada SPPD yang sudah ditolak atau selesai.');
        }

        return BusinessTripExpense::create([
            'tenant_id' => $order->tenant_id,
            'business_trip_order_id' => $order->id,
            'expense_category' => $data['expense_category'],
            'amount' => (float) $data['amount'],
            'expense_date' => $data['expense_date'] ?? date('Y-m-d'),
            'description' => $data['description'] ?? null,
            'receipt_path' => $data['receipt_path'] ?? null,
            'is_verified' => $data['is_verified'] ?? true,
        ]);
    }

    /**
     * Calculate and finalize reconciliation settlement.
     */
    public function finalizeSettlement(BusinessTripOrder $order, User $auditor, ?string $notes = null): BusinessTripSettlement
    {
        return DB::transaction(function () use ($order, $auditor, $notes) {
            /** @var BusinessTripOrder $lockedOrder */
            $lockedOrder = BusinessTripOrder::withoutGlobalScopes()
                ->whereKey($order->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (!in_array($lockedOrder->status, ['approved', 'ongoing'], true)) {
                throw new InvalidArgumentException('Penyelesaian (settlement) hanya dapat diproses untuk SPPD yang telah disetujui atau sedang berlangsung.');
            }

            $totalAdvance = (float) $lockedOrder->advances()
                ->where('status', 'disbursed')
                ->sum('amount_approved');

            $totalExpenses = (float) $lockedOrder->expenses()
                ->sum('amount');

            $balance = $totalExpenses - $totalAdvance;

            $settlement = BusinessTripSettlement::updateOrCreate(
                [
                    'tenant_id' => $lockedOrder->tenant_id,
                    'business_trip_order_id' => $lockedOrder->id,
                ],
                [
                    'total_advance' => $totalAdvance,
                    'total_expenses' => $totalExpenses,
                    'balance_amount' => $balance,
                    'status' => 'finalized',
                    'audited_by' => $auditor->id,
                    'audited_at' => now(),
                    'settled_at' => now(),
                    'notes' => $notes,
                ]
            );

            $lockedOrder->status = 'completed';
            $lockedOrder->save();
            $order->refresh();

            return $settlement;
        });
    }
}

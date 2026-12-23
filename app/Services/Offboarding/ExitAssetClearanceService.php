<?php

namespace App\Services\Offboarding;

use App\Models\Employee;
use App\Models\User;
use App\Models\CompanyAsset;
use App\Models\AssetHandoverBast;
use App\Models\AssetHandoverItem;
use App\Models\SystemAccessRevocationLog;
use Carbon\Carbon;

class ExitAssetClearanceService
{
    /**
     * Create an official Berita Acara Serah Terima (BAST) Pengembalian Aset
     */
    public function createBast(Employee $employee, array $itemsData, string $officerName, string $officerPosition, ?int $clearanceId = null): AssetHandoverBast
    {
        $tenantId = $employee->tenant_id;
        $nextNum = AssetHandoverBast::where('tenant_id', $tenantId)->count() + 1;
        $bastNumber = sprintf('BAST-ASSET-%s-%04d', date('Y'), $nextNum);

        $bast = AssetHandoverBast::create([
            'tenant_id' => $tenantId,
            'company_id' => $employee->company_id,
            'bast_number' => $bastNumber,
            'employee_id' => $employee->id,
            'offboarding_clearance_id' => $clearanceId,
            'handover_date' => Carbon::today()->toDateString(),
            'status' => 'draft',
            'officer_name' => $officerName,
            'officer_position' => $officerPosition,
        ]);

        $totalCompensation = 0.0;

        foreach ($itemsData as $item) {
            $companyAsset = null;
            if (!empty($item['company_asset_id'])) {
                $companyAsset = CompanyAsset::where('tenant_id', $tenantId)->find($item['company_asset_id']);
            }

            $condition = $item['condition_on_return'] ?? 'good';
            $compensation = (float) ($item['compensation_amount'] ?? 0.0);
            $totalCompensation += $compensation;

            AssetHandoverItem::create([
                'asset_handover_bast_id' => $bast->id,
                'company_asset_id' => $companyAsset?->id,
                'asset_name' => $item['asset_name'] ?? ($companyAsset?->name ?? 'Aset Perusahaan'),
                'serial_number' => $item['serial_number'] ?? $companyAsset?->serial_number,
                'condition_on_return' => $condition,
                'compensation_amount' => $compensation,
                'notes' => $item['notes'] ?? null,
            ]);
        }

        $bast->update(['total_compensation_due' => $totalCompensation]);

        return $bast->load('items');
    }

    /**
     * Complete and sign BAST, update physical asset inventory, and trigger tenant-scoped access revocation.
     */
    public function signAndCompleteBast(AssetHandoverBast $bast, string $employeeSignature, string $officerSignature): AssetHandoverBast
    {
        return \Illuminate\Support\Facades\DB::transaction(function () use ($bast, $employeeSignature, $officerSignature) {
            /** @var AssetHandoverBast $lockedBast */
            $lockedBast = AssetHandoverBast::withoutGlobalScopes()
                ->whereKey($bast->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedBast->status === 'completed') {
                return $lockedBast->fresh(['items', 'accessRevocationLogs']);
            }

            $lockedBast->update([
                'status' => 'completed',
                'employee_signature_token' => $employeeSignature,
                'officer_signature_token' => $officerSignature,
                'signed_at' => now(),
            ]);

            // Update physical inventory status for each linked company asset
            foreach ($lockedBast->items()->with('companyAsset')->get() as $item) {
                if ($item->companyAsset) {
                    $newStatus = match ($item->condition_on_return) {
                        'good' => 'available',
                        'minor_damage' => 'in_repair',
                        'severe_damage', 'lost' => 'retired',
                        default => 'available',
                    };

                    $item->companyAsset->update([
                        'status' => $newStatus,
                        'assigned_employee_id' => null,
                        'notes' => "Dikembalikan via BAST {$lockedBast->bast_number} dengan kondisi: {$item->condition_on_return}",
                    ]);
                }
            }

            // Trigger tenant-scoped access revocation
            $this->triggerAutomatedAccessRevocation($lockedBast);

            return $lockedBast->fresh(['items', 'accessRevocationLogs']);
        });
    }

    /**
     * Revoke internal Giggs tenant access (tenant-scoped sessions only) and log external IT de-provisioning checklist.
     */
    public function triggerAutomatedAccessRevocation(AssetHandoverBast $bast): void
    {
        $employee = $bast->employee;
        $tenantId = (int) $bast->tenant_id;
        $companyId = $bast->company_id;

        // Revoke ONLY this tenant's membership & sessions belonging to this tenant (preserve other tenants for multi-tenant users)
        if ($employee && $employee->user_id) {
            $user = User::find($employee->user_id);
            if ($user && !$user->is_super_admin) {
                $user->tenants()->detach($tenantId);
                $remainingTenant = $user->tenants()->first();

                if ((int) $user->active_tenant_id === $tenantId) {
                    $user->active_tenant_id = $remainingTenant?->id;
                    $user->save();
                }

                $sessions = \Illuminate\Support\Facades\DB::table('sessions')
                    ->where('user_id', $user->id)
                    ->get(['id', 'payload']);

                foreach ($sessions as $sessionRow) {
                    // If user has no remaining tenants, terminate all sessions; otherwise terminate only sessions bound to this tenant
                    if (!$remainingTenant) {
                        \Illuminate\Support\Facades\DB::table('sessions')->where('id', $sessionRow->id)->delete();
                        continue;
                    }

                    $decoded = @unserialize(base64_decode((string) $sessionRow->payload), ['allowed_classes' => false]);
                    $sessionTenantId = is_array($decoded) ? ($decoded['active_tenant_id'] ?? null) : null;
                    if ($sessionTenantId !== null && (int) $sessionTenantId === $tenantId) {
                        \Illuminate\Support\Facades\DB::table('sessions')->where('id', $sessionRow->id)->delete();
                    }
                }
            }
        }

        $targetSystems = [
            'Giggs Core Employee Portal' => [
                'identifier' => $employee->email,
                'status' => 'revoked',
                'log' => 'Akses ruang kerja tenant pada portal Giggs telah dicabut dan sesi aktif untuk tenant ini telah dihentikan.',
            ],
            'Google Workspace / Corporate Email' => [
                'identifier' => $employee->email,
                'status' => 'pending_manual',
                'log' => 'Antrean pencabutan akses dibuat untuk ditindaklanjuti secara manual oleh tim IT (belum terhubung ke API eksternal).',
            ],
            'Microsoft 365 & Active Directory' => [
                'identifier' => $employee->email,
                'status' => 'pending_manual',
                'log' => 'Antrean pencabutan akses dibuat untuk ditindaklanjuti secara manual oleh tim IT (belum terhubung ke API eksternal).',
            ],
            'Corporate Slack / Communication' => [
                'identifier' => $employee->email,
                'status' => 'pending_manual',
                'log' => 'Antrean pencabutan akses dibuat untuk ditindaklanjuti secara manual oleh tim IT (belum terhubung ke API eksternal).',
            ],
            'Corporate VPN & Internal Gateway' => [
                'identifier' => $employee->employee_number . '@vpn',
                'status' => 'pending_manual',
                'log' => 'Antrean pencabutan akses dibuat untuk ditindaklanjuti secara manual oleh tim IT (belum terhubung ke API eksternal).',
            ],
        ];

        foreach ($targetSystems as $systemName => $meta) {
            SystemAccessRevocationLog::firstOrCreate(
                [
                    'tenant_id' => $tenantId,
                    'employee_id' => $employee->id,
                    'system_name' => $systemName,
                ],
                [
                    'company_id' => $companyId,
                    'asset_handover_bast_id' => $bast->id,
                    'account_identifier' => $meta['identifier'],
                    'revocation_status' => $meta['status'],
                    'revoked_at' => now(),
                    'api_response_log' => $meta['log'],
                ]
            );
        }
    }

    /**
     * Manual revocation of an individual system
     */
    public function revokeSystemAccess(Employee $employee, string $systemName, ?User $revoker = null): SystemAccessRevocationLog
    {
        return SystemAccessRevocationLog::updateOrCreate(
            [
                'tenant_id' => $employee->tenant_id,
                'employee_id' => $employee->id,
                'system_name' => $systemName,
            ],
            [
                'company_id' => $employee->company_id,
                'account_identifier' => $employee->email,
                'revocation_status' => 'revoked',
                'revoked_at' => now(),
                'revoked_by_user_id' => $revoker?->id,
                'api_response_log' => "Manually triggered revocation verified by {$revoker?->name}.",
            ]
        );
    }
}

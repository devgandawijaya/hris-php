<?php

namespace App\Services\Infrastructure;

use App\Models\Company;
use App\Models\DisasterRecoveryConfig;
use App\Models\DisasterRecoveryDrillLog;
use Carbon\Carbon;

class DisasterRecoveryService
{
    /**
     * Get or create active multi-region Disaster Recovery configuration without overwriting failover state.
     */
    public function getOrCreateConfig(
        Company $company,
        string $primaryRegion = 'ap-southeast-3 (Jakarta)',
        string $standbyRegion = 'ap-southeast-1 (Singapore)',
        int $rpoMinutes = 5,
        int $rtoMinutes = 15
    ): DisasterRecoveryConfig {
        return DisasterRecoveryConfig::firstOrCreate(
            [
                'tenant_id' => $company->tenant_id,
                'company_id' => $company->id,
            ],
            [
                'primary_region' => $primaryRegion,
                'standby_region' => $standbyRegion,
                'replication_mode' => 'synchronous',
                'rpo_target_minutes' => $rpoMinutes,
                'rto_target_minutes' => $rtoMinutes,
                'current_replication_lag_ms' => 85,
                'health_status' => 'healthy',
                'last_heartbeat_at' => Carbon::now(),
            ]
        );
    }

    /**
     * Execute a simulated Disaster Recovery drill run and record honest RPO/RTO compliance status.
     */
    public function executeDrillRun(
        DisasterRecoveryConfig $config,
        string $scenarioType,
        int $failoverDurationSeconds = 180,
        int $dataLossRecordsCount = 0,
        string $leadAuditorName = 'Tim Infrastruktur & SecOps Cloud'
    ): DisasterRecoveryDrillLog {
        $rpoAchieved = ($dataLossRecordsCount === 0);
        $rtoAchieved = ($failoverDurationSeconds <= ($config->rto_target_minutes * 60));

        $status = ($rpoAchieved && $rtoAchieved) ? 'passed' : 'failed';
        $scenarioLabel = str_replace('_', ' ', $scenarioType);

        if ($rpoAchieved && $rtoAchieved) {
            $summary = sprintf(
                'Latihan simulasi DR skenario %s berhasil diselesaikan dalam %d detik (RTO Target: %d menit). Integritas data 100%% tanpa kehilangan record (RPO Target: %d menit).',
                $scenarioLabel,
                $failoverDurationSeconds,
                $config->rto_target_minutes,
                $config->rpo_target_minutes
            );
        } else {
            $summary = sprintf(
                'Latihan simulasi DR skenario %s belum memenuhi target SLA: durasi failover %d detik (RTO Target: %d menit, %s) dengan kehilangan %d record (RPO Target: %d menit, %s). Perlu tindak lanjut teknis.',
                $scenarioLabel,
                $failoverDurationSeconds,
                $config->rto_target_minutes,
                $rtoAchieved ? 'tercapai' : 'terlampaui',
                $dataLossRecordsCount,
                $config->rpo_target_minutes,
                $rpoAchieved ? 'tercapai' : 'tidak tercapai'
            );
        }

        return DisasterRecoveryDrillLog::create([
            'tenant_id' => $config->tenant_id,
            'company_id' => $config->company_id,
            'drill_date' => Carbon::today()->toDateString(),
            'scenario_type' => $scenarioType,
            'actual_failover_duration_seconds' => $failoverDurationSeconds,
            'data_loss_records_count' => $dataLossRecordsCount,
            'rpo_target_achieved' => $rpoAchieved,
            'rto_target_achieved' => $rtoAchieved,
            'audit_summary' => $summary,
            'lead_auditor_name' => $leadAuditorName,
            'status' => $status,
        ]);
    }

    /**
     * Trigger simulated emergency failover switch to standby region.
     */
    public function triggerFailover(DisasterRecoveryConfig $config): DisasterRecoveryConfig
    {
        $oldPrimary = $config->primary_region;
        $config->primary_region = $config->standby_region;
        $config->standby_region = $oldPrimary;
        $config->health_status = 'failed_over';
        $config->last_heartbeat_at = Carbon::now();
        $config->save();

        return $config;
    }
}

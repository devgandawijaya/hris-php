<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Tenant-scoped document number tables whose global unique() constraint
     * caused cross-tenant collisions when Tenant #2 generated its first record.
     */
    protected array $tenantUniqueColumns = [
        ['employee_warnings', 'letter_number'],
        ['hr_helpdesk_tickets', 'ticket_number'],
        ['business_trip_orders', 'sppd_number'],
        ['work_experience_letters', 'letter_number'],
        ['training_certificates', 'certificate_number'],
        ['workplace_incidents', 'incident_number'],
        ['bpjs_jkk_claims', 'claim_number'],
        ['overtime_orders', 'order_number'],
        ['bipartite_meetings', 'meeting_number'],
        ['wltk_reports', 'report_number'],
        ['ijp_vacancies', 'vacancy_code'],
        ['asset_handover_basts', 'bast_number'],
        ['disability_employment_audits', 'audit_code'],
        ['jkp_claim_certifications', 'certificate_number'],
        ['employee_cooperatives', 'member_number'],
        ['continuous_shift_rosters', 'roster_code'],
        ['tripartite_industrial_disputes', 'case_number'],
        ['ppks_complaint_cases', 'ticket_number'],
        ['voluntary_separation_programs', 'program_code'],
        ['flex_benefit_claims', 'claim_number'],
        ['esop_grants', 'grant_number'],
        ['pdp_dsar_requests', 'request_number'],
        ['pdp_breach_incident_logs', 'incident_number'],
    ];

    public function up(): void
    {
        if (Schema::hasTable('users') && !Schema::hasColumn('users', 'is_active')) {
            Schema::table('users', function (Blueprint $table) {
                $table->boolean('is_active')->default(true)->after('is_super_admin');
            });
        }

        if (Schema::hasTable('cron_execution_logs') && !Schema::hasColumn('cron_execution_logs', 'tenant_id')) {
            Schema::table('cron_execution_logs', function (Blueprint $table) {
                $table->foreignId('tenant_id')->nullable()->after('id')->constrained('tenants')->nullOnDelete();
                $table->index(['tenant_id', 'command_name', 'executed_at'], 'cron_logs_tenant_cmd_idx');
            });
        }

        foreach ($this->tenantUniqueColumns as [$tableName, $column]) {
            if (!Schema::hasTable($tableName) || !Schema::hasColumn($tableName, 'tenant_id') || !Schema::hasColumn($tableName, $column)) {
                continue;
            }

            try {
                Schema::table($tableName, function (Blueprint $table) use ($column) {
                    $table->dropUnique([$column]);
                });
            } catch (\Throwable $e) {
                // Constraint may already be dropped or named differently
            }

            try {
                Schema::table($tableName, function (Blueprint $table) use ($tableName, $column) {
                    $table->unique(['tenant_id', $column], "{$tableName}_tenant_{$column}_uq");
                });
            } catch (\Throwable $e) {
                // Composite unique index already exists
            }
        }
    }

    public function down(): void
    {
        foreach ($this->tenantUniqueColumns as [$tableName, $column]) {
            if (!Schema::hasTable($tableName)) {
                continue;
            }
            try {
                Schema::table($tableName, function (Blueprint $table) use ($tableName, $column) {
                    $table->dropUnique("{$tableName}_tenant_{$column}_uq");
                });
            } catch (\Throwable $e) {
            }
        }

        if (Schema::hasTable('cron_execution_logs') && Schema::hasColumn('cron_execution_logs', 'tenant_id')) {
            Schema::table('cron_execution_logs', function (Blueprint $table) {
                $table->dropIndex('cron_logs_tenant_cmd_idx');
                $table->dropConstrainedForeignId('tenant_id');
            });
        }

        if (Schema::hasTable('users') && Schema::hasColumn('users', 'is_active')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('is_active');
            });
        }
    }
};

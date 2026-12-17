<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscription_invoices', function (Blueprint $table) {
            if (!Schema::hasColumn('subscription_invoices', 'target_plan_id')) {
                $table->unsignedBigInteger('target_plan_id')->nullable()->after('subscription_id');
            }
            if (!Schema::hasColumn('subscription_invoices', 'target_billing_cycle')) {
                $table->string('target_billing_cycle', 20)->nullable()->after('target_plan_id');
            }
        });
    }

    public function down(): void
    {
        Schema::table('subscription_invoices', function (Blueprint $table) {
            $cols = array_filter(
                ['target_plan_id', 'target_billing_cycle'],
                fn (string $col) => Schema::hasColumn('subscription_invoices', $col)
            );
            if (!empty($cols)) {
                $table->dropColumn($cols);
            }
        });
    }
};

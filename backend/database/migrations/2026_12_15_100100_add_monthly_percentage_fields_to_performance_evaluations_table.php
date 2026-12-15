<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('performance_evaluations', function (Blueprint $table) {
            $table->unsignedSmallInteger('reference_year')->nullable()->after('period');
            $table->string('reference_month', 7)->nullable()->after('reference_year');
            $table->decimal('score', 5, 2)->nullable()->change();
            $table->decimal('max_score', 5, 2)->default(100.00)->after('score');
            $table->decimal('percentage', 5, 2)->nullable()->after('max_score');

            $table->index(['tenant_id', 'employee_id', 'reference_year', 'cycle'], 'perf_eval_tenant_emp_year_cycle_idx');
            $table->index(['tenant_id', 'reference_month'], 'perf_eval_tenant_ref_month_idx');
        });
    }

    public function down(): void
    {
        Schema::table('performance_evaluations', function (Blueprint $table) {
            $table->dropIndex('perf_eval_tenant_emp_year_cycle_idx');
            $table->dropIndex('perf_eval_tenant_ref_month_idx');
            $table->dropColumn(['reference_year', 'reference_month', 'max_score', 'percentage']);
            $table->decimal('score', 4, 2)->nullable()->change();
        });
    }
};

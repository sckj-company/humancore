<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('performance_evaluations', function (Blueprint $table) {
            $table->string('target_type', 20)
                ->default('employee')
                ->after('tenant_id');
            $table->foreignId('employee_id')->nullable()->change();
            $table->foreignId('department_id')
                ->nullable()
                ->after('employee_id')
                ->constrained('departments')
                ->nullOnDelete();
            $table->foreignId('position_id')
                ->nullable()
                ->after('department_id')
                ->constrained('positions')
                ->nullOnDelete();

            $table->index(['tenant_id', 'target_type', 'reference_month'], 'perf_eval_tenant_target_month_idx');
        });
    }

    public function down(): void
    {
        Schema::table('performance_evaluations', function (Blueprint $table) {
            $table->dropIndex('perf_eval_tenant_target_month_idx');
            $table->dropConstrainedForeignId('position_id');
            $table->dropConstrainedForeignId('department_id');
            $table->dropColumn('target_type');
        });
    }
};

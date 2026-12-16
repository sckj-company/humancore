<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deductions', function (Blueprint $table) {
            $table->foreignId('department_id')
                ->nullable()
                ->after('employee_id')
                ->constrained('departments')
                ->nullOnDelete();
            $table->string('reference_month', 7)
                ->nullable()
                ->after('starts_at');

            $table->index(['tenant_id', 'department_id', 'reference_month'], 'deductions_tenant_dept_month_idx');
        });
    }

    public function down(): void
    {
        Schema::table('deductions', function (Blueprint $table) {
            $table->dropIndex('deductions_tenant_dept_month_idx');
            $table->dropConstrainedForeignId('department_id');
            $table->dropColumn('reference_month');
        });
    }
};

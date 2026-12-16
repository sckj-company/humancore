<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employee_bonuses', function (Blueprint $table) {
            $table->foreignId('department_id')
                ->nullable()
                ->after('employee_id')
                ->constrained('departments')
                ->nullOnDelete();
            $table->string('amount_type', 20)
                ->default('fixed')
                ->after('name');
            $table->decimal('amount', 14, 2)->default(0)->change();
            $table->decimal('percentage', 6, 2)
                ->nullable()
                ->after('amount');

            $table->index(['tenant_id', 'department_id', 'reference_month'], 'emp_bonuses_tenant_dept_month_idx');
        });
    }

    public function down(): void
    {
        Schema::table('employee_bonuses', function (Blueprint $table) {
            $table->dropIndex('emp_bonuses_tenant_dept_month_idx');
            $table->dropConstrainedForeignId('department_id');
            $table->dropColumn(['amount_type', 'percentage']);
        });
    }
};

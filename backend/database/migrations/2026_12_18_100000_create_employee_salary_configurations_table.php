<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_salary_configurations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('title')->nullable();
            $table->decimal('base_salary', 14, 2)->default(0);
            $table->decimal('overtime_hourly_rate', 14, 2)->nullable();
            $table->decimal('meal_allowance', 14, 2)->default(0);
            $table->string('meal_allowance_period', 16)->default('daily');
            $table->decimal('transport_allowance', 14, 2)->default(0);
            $table->string('transport_allowance_period', 16)->default('daily');
            $table->decimal('housing_allowance', 14, 2)->default(0);
            $table->decimal('function_allowance', 14, 2)->default(0);
            $table->decimal('vacation_allowance', 14, 2)->default(0);
            $table->decimal('christmas_allowance', 14, 2)->default(0);
            $table->decimal('family_allowance', 14, 2)->default(0);
            $table->decimal('additional_allowance', 14, 2)->default(0);
            $table->decimal('bonus_allowance', 14, 2)->default(0);
            $table->json('other_allowances')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['employee_id', 'id'], 'emp_salary_cfg_emp_id_idx');
            $table->index(['tenant_id', 'employee_id'], 'emp_salary_cfg_tenant_emp_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_salary_configurations');
    }
};

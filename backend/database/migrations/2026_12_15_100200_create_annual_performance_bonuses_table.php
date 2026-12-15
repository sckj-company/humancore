<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('annual_performance_bonuses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_contract_id')->nullable()->constrained('employee_contracts')->nullOnDelete();
            $table->unsignedSmallInteger('reference_year');
            $table->unsignedTinyInteger('months_evaluated')->default(0);
            $table->decimal('average_percentage', 5, 2)->default(0);
            $table->decimal('annual_bonus_target', 14, 2)->default(0);
            $table->decimal('calculated_amount', 14, 2)->default(0);
            $table->foreignId('annual_evaluation_id')->nullable()->constrained('performance_evaluations')->nullOnDelete();
            $table->foreignId('employee_bonus_id')->nullable()->constrained('employee_bonuses')->nullOnDelete();
            $table->string('payment_reference_month', 7)->nullable();
            $table->string('status', 20)->default('draft');
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['tenant_id', 'reference_year', 'status'], 'apb_tenant_year_status_idx');
            $table->index(['tenant_id', 'employee_id', 'reference_year'], 'apb_tenant_emp_year_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('annual_performance_bonuses');
    }
};

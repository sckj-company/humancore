<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workday_swap_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->date('original_work_date');
            $table->date('compensation_date');
            $table->text('reason')->nullable();
            $table->string('status', 30)->default('pending');
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->text('rejected_reason')->nullable();
            $table->string('signed_document_path')->nullable();
            $table->string('signed_document_name')->nullable();
            $table->timestamp('signed_document_uploaded_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['tenant_id', 'employee_id', 'status'], 'wsr_tenant_emp_status_idx');
            $table->index(['tenant_id', 'original_work_date'], 'wsr_tenant_orig_date_idx');
            $table->index(['tenant_id', 'compensation_date'], 'wsr_tenant_comp_date_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workday_swap_requests');
    }
};

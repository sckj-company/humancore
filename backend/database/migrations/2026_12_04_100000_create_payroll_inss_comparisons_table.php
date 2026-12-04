<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payroll_inss_comparisons', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('payroll_period_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('year');
            $table->unsignedTinyInteger('month');
            $table->string('pdf_url', 1024)->nullable();
            $table->string('pdf_public_id', 512)->nullable();
            $table->string('pdf_filename', 255)->nullable();
            $table->decimal('pdf_total_inss', 15, 2)->default(0);
            $table->decimal('system_total_inss', 15, 2)->default(0);
            $table->boolean('aligned')->default(false);
            $table->unsignedInteger('total_issues')->default(0);
            $table->json('totals_differences')->nullable();
            $table->json('report_payload')->nullable();
            $table->foreignId('compared_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('compared_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'payroll_period_id'], 'pic_tenant_period_unique');
            $table->index(['tenant_id', 'year', 'month'], 'pic_tenant_year_month_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_inss_comparisons');
    }
};

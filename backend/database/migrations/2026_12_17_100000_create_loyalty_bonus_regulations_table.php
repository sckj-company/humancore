<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('loyalty_bonus_regulations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('reference_year');
            $table->string('name', 150);
            $table->date('seniority_start_date')->default('2023-01-01');
            $table->json('seniority_tiers');
            $table->json('position_factors');
            $table->json('monthly_weights');
            $table->json('evaluator_weights');
            $table->json('attendance_rules');
            $table->json('grade_thresholds');
            $table->string('mutual_agreement_cutoff_mmdd', 5)->default('05-01');
            $table->decimal('mutual_agreement_payout_rate', 5, 4)->default(0.5000);
            $table->string('payment_mmdd', 5)->default('12-24');
            $table->timestamp('published_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['tenant_id', 'reference_year', 'is_active'], 'lbr_tenant_year_active_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('loyalty_bonus_regulations');
    }
};

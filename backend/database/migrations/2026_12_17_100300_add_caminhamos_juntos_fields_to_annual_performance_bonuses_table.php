<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('annual_performance_bonuses', function (Blueprint $table) {
            $table->string('calculation_mode', 30)->default('contract_target')->after('employee_contract_id');
            $table->foreignId('regulation_id')->nullable()->after('calculation_mode')->constrained('loyalty_bonus_regulations')->nullOnDelete();
            $table->unsignedTinyInteger('seniority_years')->nullable()->after('regulation_id');
            $table->decimal('seniority_base_amount', 14, 2)->nullable()->after('seniority_years');
            $table->decimal('position_factor', 5, 2)->nullable()->after('seniority_base_amount');

            $table->decimal('a1_score', 6, 4)->nullable()->after('position_factor');
            $table->decimal('a2_score', 6, 4)->nullable()->after('a1_score');
            $table->decimal('company_efficiency_factor', 6, 4)->nullable()->after('a2_score');
            $table->decimal('employee_annual_factor', 6, 4)->nullable()->after('company_efficiency_factor');
            $table->decimal('b_score', 6, 4)->nullable()->after('employee_annual_factor');
            $table->decimal('annual_performance_factor', 6, 4)->nullable()->after('b_score');
            $table->decimal('monthly_bonus_amount', 14, 2)->nullable()->after('annual_performance_factor');

            $table->decimal('payout_percentage', 5, 2)->default(100.00)->after('calculated_amount');
            $table->foreignId('paying_tenant_id')->nullable()->after('payout_percentage')->constrained('tenants')->nullOnDelete();
            $table->string('payment_method', 20)->nullable()->after('payment_reference_month');
            $table->date('scheduled_payment_date')->nullable()->after('payment_method');

            $table->foreignId('pre_evaluated_by')->nullable()->after('status')->constrained('users')->nullOnDelete();
            $table->timestamp('pre_evaluated_at')->nullable()->after('pre_evaluated_by');
            $table->foreignId('director_reviewed_by')->nullable()->after('pre_evaluated_at')->constrained('users')->nullOnDelete();
            $table->timestamp('director_reviewed_at')->nullable()->after('director_reviewed_by');
            $table->foreignId('published_by')->nullable()->after('director_reviewed_at')->constrained('users')->nullOnDelete();
            $table->timestamp('published_at')->nullable()->after('published_by');
            $table->foreignId('revoked_by')->nullable()->after('approved_at')->constrained('users')->nullOnDelete();
            $table->timestamp('revoked_at')->nullable()->after('revoked_by');
            $table->text('revocation_reason')->nullable()->after('revoked_at');
            $table->foreignId('signature_request_id')->nullable()->after('revocation_reason')->constrained('signature_requests')->nullOnDelete();
            $table->timestamp('paid_at')->nullable()->after('signature_request_id');
        });
    }

    public function down(): void
    {
        Schema::table('annual_performance_bonuses', function (Blueprint $table) {
            $table->dropForeign(['regulation_id']);
            $table->dropForeign(['paying_tenant_id']);
            $table->dropForeign(['pre_evaluated_by']);
            $table->dropForeign(['director_reviewed_by']);
            $table->dropForeign(['published_by']);
            $table->dropForeign(['revoked_by']);
            $table->dropForeign(['signature_request_id']);
            $table->dropColumn([
                'calculation_mode',
                'regulation_id',
                'seniority_years',
                'seniority_base_amount',
                'position_factor',
                'a1_score',
                'a2_score',
                'company_efficiency_factor',
                'employee_annual_factor',
                'b_score',
                'annual_performance_factor',
                'monthly_bonus_amount',
                'payout_percentage',
                'paying_tenant_id',
                'payment_method',
                'scheduled_payment_date',
                'pre_evaluated_by',
                'pre_evaluated_at',
                'director_reviewed_by',
                'director_reviewed_at',
                'published_by',
                'published_at',
                'revoked_by',
                'revoked_at',
                'revocation_reason',
                'signature_request_id',
                'paid_at',
            ]);
        });
    }
};

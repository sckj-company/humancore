<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('performance_evaluations', function (Blueprint $table) {
            $table->decimal('attendance_score', 5, 2)->nullable()->after('percentage');
            $table->json('attendance_breakdown')->nullable()->after('attendance_score');
            $table->boolean('has_disciplinary_veto')->default(false)->after('attendance_breakdown');
            $table->text('veto_reason')->nullable()->after('has_disciplinary_veto');

            $table->foreignId('supervisor_id')->nullable()->after('veto_reason')->constrained('users')->nullOnDelete();
            $table->json('supervisor_scores')->nullable()->after('supervisor_id');
            $table->decimal('supervisor_monthly_score', 5, 2)->nullable()->after('supervisor_scores');
            $table->timestamp('supervisor_submitted_at')->nullable()->after('supervisor_monthly_score');

            $table->foreignId('manager_id')->nullable()->after('supervisor_submitted_at')->constrained('users')->nullOnDelete();
            $table->json('manager_scores')->nullable()->after('manager_id');
            $table->decimal('manager_monthly_score', 5, 2)->nullable()->after('manager_scores');
            $table->timestamp('manager_submitted_at')->nullable()->after('manager_monthly_score');

            $table->string('grade', 5)->nullable()->after('manager_submitted_at');
        });
    }

    public function down(): void
    {
        Schema::table('performance_evaluations', function (Blueprint $table) {
            $table->dropForeign(['supervisor_id']);
            $table->dropForeign(['manager_id']);
            $table->dropColumn([
                'attendance_score',
                'attendance_breakdown',
                'has_disciplinary_veto',
                'veto_reason',
                'supervisor_id',
                'supervisor_scores',
                'supervisor_monthly_score',
                'supervisor_submitted_at',
                'manager_id',
                'manager_scores',
                'manager_monthly_score',
                'manager_submitted_at',
                'grade',
            ]);
        });
    }
};

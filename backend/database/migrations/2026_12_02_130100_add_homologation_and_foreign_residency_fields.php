<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employee_contracts', function (Blueprint $table): void {
            $table->boolean('is_homologated')->default(false)->after('is_active');
            $table->date('homologated_at')->nullable()->after('is_homologated');
            $table->string('homologation_document_path', 500)->nullable()->after('homologated_at');
        });

        Schema::table('employees', function (Blueprint $table): void {
            $table->string('foreign_residency_type', 50)->nullable()->after('nationality');
        });
    }

    public function down(): void
    {
        Schema::table('employee_contracts', function (Blueprint $table): void {
            $table->dropColumn(['is_homologated', 'homologated_at', 'homologation_document_path']);
        });

        Schema::table('employees', function (Blueprint $table): void {
            $table->dropColumn('foreign_residency_type');
        });
    }
};


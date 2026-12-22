<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employee_contracts', function (Blueprint $table): void {
            $table->unsignedInteger('current_version')->default(1)->after('notes');
        });

        Schema::create('employee_contract_versions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('contract_id')->constrained('employee_contracts')->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->unsignedInteger('version_number');
            $table->string('action', 32)->default('updated');
            $table->text('reason')->nullable();
            $table->json('snapshot');
            $table->json('changes')->nullable();
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('restored_from_version_id')
                ->nullable()
                ->constrained('employee_contract_versions')
                ->nullOnDelete();
            $table->timestamps();

            $table->unique(['contract_id', 'version_number'], 'ec_versions_contract_version_unique');
            $table->index(['tenant_id', 'contract_id'], 'ec_versions_tenant_contract_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_contract_versions');

        Schema::table('employee_contracts', function (Blueprint $table): void {
            $table->dropColumn('current_version');
        });
    }
};

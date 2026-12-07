<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payroll_records', function (Blueprint $table) {
            $table->boolean('apply_inss')->default(true)->after('irt_taxable_base');
            $table->boolean('apply_irt')->default(true)->after('apply_inss');
        });
    }

    public function down(): void
    {
        Schema::table('payroll_records', function (Blueprint $table) {
            $table->dropColumn(['apply_inss', 'apply_irt']);
        });
    }
};

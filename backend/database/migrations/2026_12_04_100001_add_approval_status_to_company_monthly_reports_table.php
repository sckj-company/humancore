<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('company_monthly_reports', function (Blueprint $table) {
            $table->string('approval_status', 32)->nullable()->after('status');
            $table->boolean('approval_status_manual')->default(false)->after('approval_status');
        });
    }

    public function down(): void
    {
        Schema::table('company_monthly_reports', function (Blueprint $table) {
            $table->dropColumn(['approval_status', 'approval_status_manual']);
        });
    }
};

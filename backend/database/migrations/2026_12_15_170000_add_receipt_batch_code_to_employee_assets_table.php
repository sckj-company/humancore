<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('employee_assets', 'receipt_batch_code')) {
            Schema::table('employee_assets', function (Blueprint $table) {
                $table->string('receipt_batch_code', 60)->nullable()->after('employee_id')->index();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('employee_assets', 'receipt_batch_code')) {
            Schema::table('employee_assets', function (Blueprint $table) {
                $table->dropIndex(['receipt_batch_code']);
                $table->dropColumn('receipt_batch_code');
            });
        }
    }
};


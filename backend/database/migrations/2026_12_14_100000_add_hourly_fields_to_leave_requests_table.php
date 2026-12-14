<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('leave_requests', function (Blueprint $table) {
            $table->decimal('total_days', 6, 2)->change();
            $table->boolean('is_hourly')->default(false)->after('total_days');
            $table->string('start_time', 5)->nullable()->after('is_hourly');
            $table->string('end_time', 5)->nullable()->after('start_time');
            $table->decimal('total_hours', 6, 2)->nullable()->after('end_time');
        });
    }

    public function down(): void
    {
        Schema::table('leave_requests', function (Blueprint $table) {
            $table->dropColumn(['is_hourly', 'start_time', 'end_time', 'total_hours']);
            $table->integer('total_days')->change();
        });
    }
};

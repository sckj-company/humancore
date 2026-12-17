<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('positions', function (Blueprint $table) {
            $table->string('bonus_category', 30)->nullable()->default('other')->after('is_management');
            $table->decimal('bonus_factor', 4, 2)->nullable()->after('bonus_category');
        });
    }

    public function down(): void
    {
        Schema::table('positions', function (Blueprint $table) {
            $table->dropColumn(['bonus_category', 'bonus_factor']);
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employee_assets', function (Blueprint $table) {
            $table->foreignId('asset_catalog_item_id')
                ->nullable()
                ->after('employee_id')
                ->constrained('asset_catalog_items')
                ->nullOnDelete();
            $table->string('image_url', 1000)
                ->nullable()
                ->after('brand_model');
        });
    }

    public function down(): void
    {
        Schema::table('employee_assets', function (Blueprint $table) {
            $table->dropConstrainedForeignId('asset_catalog_item_id');
            $table->dropColumn('image_url');
        });
    }
};

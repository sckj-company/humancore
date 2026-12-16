<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('asset_catalog_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name', 190);
            $table->string('category', 50);
            $table->string('asset_code', 100)->nullable();
            $table->string('serial_number', 150)->nullable();
            $table->string('brand_model', 150)->nullable();
            $table->string('default_condition', 40)->default('new');
            $table->decimal('estimated_value', 14, 2)->default(0);
            $table->string('image_url', 1000)->nullable();
            $table->json('images')->nullable();
            $table->text('notes')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();

            $table->index(['tenant_id', 'category', 'is_active'], 'asset_catalog_tenant_cat_active_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('asset_catalog_items');
    }
};

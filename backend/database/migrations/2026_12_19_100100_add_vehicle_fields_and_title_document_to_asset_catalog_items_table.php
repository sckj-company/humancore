<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('asset_catalog_items', function (Blueprint $table): void {
            $table->string('title_document_path', 500)->nullable()->after('images');
            $table->string('title_document_name', 255)->nullable()->after('title_document_path');
            $table->string('title_document_mime', 150)->nullable()->after('title_document_name');
            $table->unsignedBigInteger('title_document_size')->nullable()->after('title_document_mime');
            $table->timestamp('title_document_uploaded_at')->nullable()->after('title_document_size');
            $table->json('vehicle_details')->nullable()->after('title_document_uploaded_at');
        });
    }

    public function down(): void
    {
        Schema::table('asset_catalog_items', function (Blueprint $table): void {
            $table->dropColumn([
                'title_document_path',
                'title_document_name',
                'title_document_mime',
                'title_document_size',
                'title_document_uploaded_at',
                'vehicle_details',
            ]);
        });
    }
};

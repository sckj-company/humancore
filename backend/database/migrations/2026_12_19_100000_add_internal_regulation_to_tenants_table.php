<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            $table->string('internal_regulation_path', 500)->nullable()->after('branding');
            $table->string('internal_regulation_name', 255)->nullable()->after('internal_regulation_path');
            $table->string('internal_regulation_mime', 150)->nullable()->after('internal_regulation_name');
            $table->unsignedBigInteger('internal_regulation_size')->nullable()->after('internal_regulation_mime');
            $table->timestamp('internal_regulation_uploaded_at')->nullable()->after('internal_regulation_size');
            $table->foreignId('internal_regulation_uploaded_by')
                ->nullable()
                ->after('internal_regulation_uploaded_at')
                ->constrained('users')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('internal_regulation_uploaded_by');
            $table->dropColumn([
                'internal_regulation_path',
                'internal_regulation_name',
                'internal_regulation_mime',
                'internal_regulation_size',
                'internal_regulation_uploaded_at',
            ]);
        });
    }
};

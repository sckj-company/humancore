<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('biometric_devices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name', 80);
            $table->string('model', 60)->default('Deli ES172');
            $table->string('device_uid', 64)->nullable();
            $table->string('ip', 255);
            $table->unsignedSmallInteger('port')->nullable();
            $table->boolean('use_https')->default(false);
            $table->boolean('verify_tls')->default(true);
            $table->text('api_key');
            $table->string('upload_token', 64)->unique();
            $table->string('timezone', 64)->default('Africa/Luanda');
            $table->unsignedSmallInteger('upload_interval')->default(60);
            $table->unsignedBigInteger('push_cursor')->nullable();
            $table->unsignedBigInteger('pull_cursor')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('last_sync_at')->nullable();
            $table->text('last_error')->nullable();
            $table->json('capabilities')->nullable();
            $table->json('version_info')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['tenant_id', 'is_active']);
            $table->unique(['tenant_id', 'device_uid'], 'uq_biometric_devices_tenant_uid');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('biometric_devices');
    }
};

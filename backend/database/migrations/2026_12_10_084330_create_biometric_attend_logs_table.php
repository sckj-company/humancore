<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('biometric_attend_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('biometric_device_id')->constrained('biometric_devices')->cascadeOnDelete();
            $table->foreignId('employee_id')->nullable()->constrained()->nullOnDelete();
            $table->string('device_user_id', 64);
            $table->dateTime('punched_at');
            $table->dateTime('punched_at_utc');
            $table->string('modes', 64)->default('');
            $table->unsignedBigInteger('device_pos')->nullable();
            $table->string('source', 16)->default('push');
            $table->string('ingest_status', 32)->default('processed');
            $table->string('ingest_message', 500)->nullable();
            $table->timestamp('received_at')->useCurrent();
            $table->timestamps();

            $table->unique(
                ['biometric_device_id', 'device_user_id', 'punched_at'],
                'uq_biometric_device_user_time'
            );
            $table->index(['tenant_id', 'punched_at_utc']);
            $table->index(['biometric_device_id', 'ingest_status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('biometric_attend_logs');
    }
};

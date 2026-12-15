<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('signature_requests', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();

            $table->string('signable_type', 100);
            $table->unsignedBigInteger('signable_id');

            $table->string('document_title', 255);
            $table->json('document_summary')->nullable();
            $table->string('document_hash', 64);

            $table->string('signer_name', 150);
            $table->string('signer_role', 120)->nullable();

            $table->string('token_hash', 64)->unique();
            $table->string('status', 20)->default('pending');

            $table->string('signature_image_path', 255)->nullable();
            $table->string('signed_ip', 45)->nullable();
            $table->text('signed_user_agent')->nullable();
            $table->timestamp('signed_at')->nullable();
            $table->timestamp('expires_at');
            $table->timestamps();

            $table->index(['tenant_id', 'signable_type', 'signable_id'], 'sig_req_tenant_signable_idx');
            $table->index(['status', 'expires_at'], 'sig_req_status_expires_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('signature_requests');
    }
};

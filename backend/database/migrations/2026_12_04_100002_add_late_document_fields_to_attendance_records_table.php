<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attendance_records', function (Blueprint $table) {
            $table->string('late_document_path', 1024)->nullable()->after('notes');
            $table->string('late_document_public_id', 512)->nullable()->after('late_document_path');
            $table->string('late_document_name', 255)->nullable()->after('late_document_public_id');
            $table->timestamp('late_document_uploaded_at')->nullable()->after('late_document_name');
            $table->foreignId('late_document_uploaded_by')->nullable()->after('late_document_uploaded_at')->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('attendance_records', function (Blueprint $table) {
            $table->dropForeign(['late_document_uploaded_by']);
            $table->dropColumn([
                'late_document_path',
                'late_document_public_id',
                'late_document_name',
                'late_document_uploaded_at',
                'late_document_uploaded_by',
            ]);
        });
    }
};

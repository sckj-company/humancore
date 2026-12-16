<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employee_contracts', function (Blueprint $table) {
            $table->string('termination_document_path', 1000)
                ->nullable()
                ->after('terminated_at');
            $table->string('termination_document_name', 255)
                ->nullable()
                ->after('termination_document_path');
            $table->timestamp('termination_document_uploaded_at')
                ->nullable()
                ->after('termination_document_name');
        });
    }

    public function down(): void
    {
        Schema::table('employee_contracts', function (Blueprint $table) {
            $table->dropColumn([
                'termination_document_path',
                'termination_document_name',
                'termination_document_uploaded_at',
            ]);
        });
    }
};

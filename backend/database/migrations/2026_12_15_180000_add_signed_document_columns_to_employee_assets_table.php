<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employee_assets', function (Blueprint $table) {
            if (! Schema::hasColumn('employee_assets', 'signed_document_path')) {
                $table->string('signed_document_path')->nullable()->after('notes');
            }
            if (! Schema::hasColumn('employee_assets', 'signed_document_name')) {
                $table->string('signed_document_name')->nullable()->after('signed_document_path');
            }
            if (! Schema::hasColumn('employee_assets', 'signed_document_mime')) {
                $table->string('signed_document_mime')->nullable()->after('signed_document_name');
            }
            if (! Schema::hasColumn('employee_assets', 'signed_document_uploaded_at')) {
                $table->timestamp('signed_document_uploaded_at')->nullable()->after('signed_document_mime');
            }
        });
    }

    public function down(): void
    {
        Schema::table('employee_assets', function (Blueprint $table) {
            $columns = [
                'signed_document_path',
                'signed_document_name',
                'signed_document_mime',
                'signed_document_uploaded_at',
            ];
            $existing = array_filter($columns, fn ($col) => Schema::hasColumn('employee_assets', $col));
            if ($existing !== []) {
                $table->dropColumn($existing);
            }
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            if (! Schema::hasColumn('employees', 'caminhamos_juntos_document_path')) {
                $table->string('caminhamos_juntos_document_path', 1000)->nullable()->after('caminhamos_juntos_enrolled_at');
            }
            if (! Schema::hasColumn('employees', 'caminhamos_juntos_document_name')) {
                $table->string('caminhamos_juntos_document_name', 255)->nullable()->after('caminhamos_juntos_document_path');
            }
            if (! Schema::hasColumn('employees', 'caminhamos_juntos_document_uploaded_at')) {
                $table->timestamp('caminhamos_juntos_document_uploaded_at')->nullable()->after('caminhamos_juntos_document_name');
            }
        });
    }

    public function down(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $cols = array_filter(
                ['caminhamos_juntos_document_path', 'caminhamos_juntos_document_name', 'caminhamos_juntos_document_uploaded_at'],
                fn (string $c) => Schema::hasColumn('employees', $c)
            );
            if (! empty($cols)) {
                $table->dropColumn($cols);
            }
        });
    }
};

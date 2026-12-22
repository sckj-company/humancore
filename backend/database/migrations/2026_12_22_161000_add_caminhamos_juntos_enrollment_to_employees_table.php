<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            if (! Schema::hasColumn('employees', 'caminhamos_juntos_enrolled')) {
                $table->boolean('caminhamos_juntos_enrolled')->default(false)->after('status');
            }
            if (! Schema::hasColumn('employees', 'caminhamos_juntos_enrolled_at')) {
                $table->timestamp('caminhamos_juntos_enrolled_at')->nullable()->after('caminhamos_juntos_enrolled');
            }
        });
    }

    public function down(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $cols = array_filter(
                ['caminhamos_juntos_enrolled', 'caminhamos_juntos_enrolled_at'],
                fn (string $c) => Schema::hasColumn('employees', $c)
            );
            if (! empty($cols)) {
                $table->dropColumn($cols);
            }
        });
    }
};

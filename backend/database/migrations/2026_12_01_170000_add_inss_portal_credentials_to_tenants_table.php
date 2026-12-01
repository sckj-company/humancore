<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->string('inss_portal_number', 150)->nullable()->after('inss_number');
            $table->text('inss_portal_password')->nullable()->after('inss_portal_number');
        });
    }

    public function down(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->dropColumn(['inss_portal_number', 'inss_portal_password']);
        });
    }
};

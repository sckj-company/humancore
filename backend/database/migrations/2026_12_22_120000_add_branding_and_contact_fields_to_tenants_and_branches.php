<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('tenants') && Schema::hasColumn('tenants', 'logo_path')) {
            Schema::table('tenants', function (Blueprint $table) {
                $table->string('logo_path', 2048)->nullable()->change();
            });
        }

        if (Schema::hasTable('branches')) {
            Schema::table('branches', function (Blueprint $table) {
                if (! Schema::hasColumn('branches', 'logo_path')) {
                    $table->string('logo_path', 2048)->nullable()->after('code');
                }
                if (! Schema::hasColumn('branches', 'province')) {
                    $table->string('province', 150)->nullable()->after('city');
                }
                if (! Schema::hasColumn('branches', 'country')) {
                    $table->string('country', 100)->nullable()->after('province');
                }
                if (! Schema::hasColumn('branches', 'postal_code')) {
                    $table->string('postal_code', 50)->nullable()->after('country');
                }
                if (! Schema::hasColumn('branches', 'website')) {
                    $table->string('website', 255)->nullable()->after('email');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('branches')) {
            Schema::table('branches', function (Blueprint $table) {
                $columns = array_values(array_filter(
                    ['logo_path', 'province', 'country', 'postal_code', 'website'],
                    fn (string $column) => Schema::hasColumn('branches', $column)
                ));
                if ($columns !== []) {
                    $table->dropColumn($columns);
                }
            });
        }

        if (Schema::hasTable('tenants') && Schema::hasColumn('tenants', 'logo_path')) {
            Schema::table('tenants', function (Blueprint $table) {
                $table->string('logo_path', 500)->nullable()->change();
            });
        }
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employee_contracts', function (Blueprint $table) {
            if (! Schema::hasColumn('employee_contracts', 'meal_allowance')) {
                $table->decimal('meal_allowance', 14, 2)->default(0)->after('annual_bonus_target');
            }
            if (! Schema::hasColumn('employee_contracts', 'transport_allowance')) {
                $table->decimal('transport_allowance', 14, 2)->default(0)->after('meal_allowance');
            }
            if (! Schema::hasColumn('employee_contracts', 'service_allowance')) {
                $table->decimal('service_allowance', 14, 2)->default(0)->after('transport_allowance');
            }
            if (! Schema::hasColumn('employee_contracts', 'attendance_bonus')) {
                $table->decimal('attendance_bonus', 14, 2)->default(0)->after('service_allowance');
            }
        });
    }

    public function down(): void
    {
        Schema::table('employee_contracts', function (Blueprint $table) {
            $cols = array_filter(
                ['meal_allowance', 'transport_allowance', 'service_allowance', 'attendance_bonus'],
                fn (string $c) => Schema::hasColumn('employee_contracts', $c)
            );
            if (! empty($cols)) {
                $table->dropColumn($cols);
            }
        });
    }
};

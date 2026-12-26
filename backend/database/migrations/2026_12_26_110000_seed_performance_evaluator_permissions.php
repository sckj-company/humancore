<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        $names = [
            'evaluate_performance_supervisor',
            'evaluate_performance_manager',
            'evaluate_performance_hr',
        ];

        $now = now();
        foreach ($names as $name) {
            $exists = DB::table('permissions')
                ->where('name', $name)
                ->where('guard_name', 'web')
                ->exists();

            if (! $exists) {
                DB::table('permissions')->insert([
                    'name' => $name,
                    'guard_name' => 'web',
                    'group_name' => 'performance',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }

        $permIds = DB::table('permissions')
            ->whereIn('name', $names)
            ->where('guard_name', 'web')
            ->pluck('id', 'name');

        $assign = function (string $roleName, array $permNames) use ($permIds): void {
            $roleId = DB::table('roles')
                ->where('name', $roleName)
                ->where('guard_name', 'web')
                ->value('id');

            if (! $roleId) {
                return;
            }

            foreach ($permNames as $pName) {
                if (isset($permIds[$pName])) {
                    DB::table('role_has_permissions')->insertOrIgnore([
                        'permission_id' => $permIds[$pName],
                        'role_id' => $roleId,
                    ]);
                }
            }
        };

        $assign('super-admin', $names);
        $assign('admin', $names);
        $assign('hr-manager', ['evaluate_performance_hr']);
        $assign('manager', ['evaluate_performance_supervisor']);

        try {
            app()[PermissionRegistrar::class]->forgetCachedPermissions();
        } catch (\Throwable) {
        }
    }

    public function down(): void
    {
        $ids = DB::table('permissions')
            ->whereIn('name', [
                'evaluate_performance_supervisor',
                'evaluate_performance_manager',
                'evaluate_performance_hr',
            ])
            ->where('guard_name', 'web')
            ->pluck('id');

        if ($ids->isNotEmpty()) {
            DB::table('role_has_permissions')->whereIn('permission_id', $ids)->delete();
            DB::table('model_has_permissions')->whereIn('permission_id', $ids)->delete();
            DB::table('permissions')->whereIn('id', $ids)->delete();
        }

        try {
            app()[PermissionRegistrar::class]->forgetCachedPermissions();
        } catch (\Throwable) {
        }
    }
};

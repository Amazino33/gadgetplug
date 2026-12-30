<?php

use App\Services\VendorRoles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

// Data migration: creates manage_customers and delete_customers and hands them
// to every vendor's default manager role (VendorRoles is the list), so whoever
// runs a shop can use the new Customers pages the day this ships. Roles a
// vendor built themselves are left alone. Owners need no grant.
//
// Only ever adds. Query builder only, no raw DDL.
return new class extends Migration
{
    private const PERMISSIONS = ['manage_customers', 'delete_customers'];

    public function up(): void
    {
        $now = now();

        foreach (self::PERMISSIONS as $name) {
            $permissionId = DB::table('permissions')->where('name', $name)->where('guard_name', 'web')->value('id')
                ?? DB::table('permissions')->insertGetId([
                    'name' => $name, 'guard_name' => 'web', 'created_at' => $now, 'updated_at' => $now,
                ]);

            $roleIds = DB::table('roles')
                ->where('guard_name', 'web')
                ->whereIn('name', VendorRoles::rolesWith($name))
                ->whereNotIn('id', DB::table('role_has_permissions')->where('permission_id', $permissionId)->select('role_id'))
                ->pluck('id');

            DB::table('role_has_permissions')->insert(
                $roleIds->map(fn ($roleId) => ['permission_id' => $permissionId, 'role_id' => $roleId])->all()
            );
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        $ids = DB::table('permissions')->whereIn('name', self::PERMISSIONS)->pluck('id');

        DB::table('model_has_permissions')->whereIn('permission_id', $ids)->delete();
        DB::table('role_has_permissions')->whereIn('permission_id', $ids)->delete();
        DB::table('permissions')->whereIn('id', $ids)->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};

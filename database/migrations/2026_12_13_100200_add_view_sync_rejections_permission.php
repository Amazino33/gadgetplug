<?php

use App\Services\VendorRoles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

// Data migration: creates view_sync_rejections and hands it to every vendor's
// default manager roles (store_admin, inventory_manager — VendorRoles is the
// list), so the people who reconcile a branch can see the offline sales the
// server refused. Roles a vendor built themselves are left alone. Owners need
// no grant — hasVendorPermission() gives them everything by ownership.
//
// Same shape as add_export_sales_permission. Only ever adds; query builder only.
return new class extends Migration
{
    private const PERMISSION = 'view_sync_rejections';

    public function up(): void
    {
        $now = now();

        $permissionId = DB::table('permissions')
            ->where('name', self::PERMISSION)
            ->where('guard_name', 'web')
            ->value('id')
            ?? DB::table('permissions')->insertGetId([
                'name'       => self::PERMISSION,
                'guard_name' => 'web',
                'created_at' => $now,
                'updated_at' => $now,
            ]);

        $roleIds = DB::table('roles')
            ->where('guard_name', 'web')
            ->whereIn('name', VendorRoles::rolesWith(self::PERMISSION))
            ->whereNotIn('id', DB::table('role_has_permissions')->where('permission_id', $permissionId)->select('role_id'))
            ->pluck('id');

        DB::table('role_has_permissions')->insert(
            $roleIds->map(fn ($roleId) => ['permission_id' => $permissionId, 'role_id' => $roleId])->all()
        );

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        $permissionId = DB::table('permissions')->where('name', self::PERMISSION)->value('id');

        if ($permissionId) {
            DB::table('model_has_permissions')->where('permission_id', $permissionId)->delete();
            DB::table('role_has_permissions')->where('permission_id', $permissionId)->delete();
            DB::table('permissions')->where('id', $permissionId)->delete();
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};

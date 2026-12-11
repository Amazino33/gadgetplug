<?php

use App\Services\VendorRoles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

// Data migration: creates export_sales and hands it to every vendor's default
// manager roles (store_admin, inventory_manager — VendorRoles is the list), so
// the people who already reconcile the cash can export it on the day this
// ships. Roles a vendor built themselves are left alone: an export carries
// every sale, payment and cost line in the period, and that is for the owner
// to grant deliberately. Owners need no grant — hasVendorPermission() gives
// them everything by ownership.
//
// Only ever adds. Query builder only, no raw DDL, so it runs the same on MySQL
// and on the SQLite test database.
return new class extends Migration
{
    private const PERMISSION = 'export_sales';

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

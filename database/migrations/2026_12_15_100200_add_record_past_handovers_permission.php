<?php

use App\Services\VendorRoles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

// Data migration: creates record_past_handovers and hands it to every vendor's
// default roles that handle cash at a branch (store_admin, inventory_manager,
// storekeeper — VendorRoles is the list). It lets them copy handovers in from
// the paper cash book. Every such entry waits for the owner to confirm it, so
// recording one settles nothing. Roles a vendor built themselves are left
// alone. Owners need no grant — hasVendorPermission() gives them everything.
//
// Same shape as add_view_monthly_statement_permission. Only ever adds; query
// builder only.
return new class extends Migration
{
    private const PERMISSION = 'record_past_handovers';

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

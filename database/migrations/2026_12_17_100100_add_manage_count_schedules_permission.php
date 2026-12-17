<?php

use App\Services\VendorRoles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

// Data migration: creates manage_count_schedules (Phase 5: count schedules per
// branch) and hands it to every vendor's default roles that already run stock
// takes (VendorRoles is the list). Roles a vendor built themselves are left
// alone; owners need no grant. Only ever adds; query builder only.
return new class extends Migration
{
    private const PERMISSION = 'manage_count_schedules';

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

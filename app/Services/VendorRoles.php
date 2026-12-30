<?php

namespace App\Services;

use App\Models\Vendor;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class VendorRoles
{
    /**
     * Default roles and the global permission names they receive.
     * Permission names come from VendorPermissionsSeeder — keep in sync.
     */
    private const ROLES = [
        'store_admin' => [
            'view_products', 'view_any_products', 'create_products', 'edit_products', 'delete_products',
            'view_order_items', 'view_any_order_items', 'edit_order_items',
            'view_vendor', 'edit_vendor',
            'view_team_members', 'invite_team_members', 'edit_team_members', 'remove_team_members',
            'access_pos', 'void_sale', 'process_return', 'close_pos_session', 'view_sales_history',
            'manage_inventory', 'view_inventory_reports', 'view_audit_sessions',
            'view_activity_log',
            'view_customer_debts',
            'manage_customers', 'delete_customers',
            'authorize_recount', 'adjust_stock',
            'approve_procurement', 'manage_procurement', 'record_purchases',
            'manage_pickings',
            'submit_cash', 'receive_cash',
            'count_stock', 'approve_stock_count',
            'view_store_settlement',
            'view_learn_page',
            'manage_stock_takes', 'map_aisles', 'manage_counters', 'manage_count_schedules',
            // What they can see. Profit is the owner's until a role is given it.
            'view_sales_totals', 'view_stock_value', 'view_other_branches',
            'export_sales', 'view_sync_rejections', 'view_monthly_statement',
            'record_past_handovers',
        ],
        'product_manager' => [
            'view_products', 'view_any_products', 'create_products', 'edit_products', 'delete_products',
            'import_products', 'export_products',
            'view_order_items', 'view_any_order_items',
            'manage_inventory',
            'view_learn_page',
        ],
        'order_manager' => [
            'view_products', 'view_any_products',
            'view_order_items', 'view_any_order_items', 'edit_order_items',
            'access_pos', 'void_sale', 'process_return', 'close_pos_session', 'view_sales_history',
            'view_learn_page',
        ],
        'inventory_manager' => [
            'view_products', 'view_any_products', 'create_products', 'edit_products', 'delete_products',
            'import_products', 'export_products',
            'view_order_items', 'view_any_order_items', 'edit_order_items',
            'view_vendor',
            'view_team_members', 'invite_team_members', 'edit_team_members',
            'access_pos', 'void_sale', 'process_return', 'close_pos_session', 'view_sales_history',
            'manage_inventory', 'view_inventory_reports', 'view_audit_sessions',
            'authorize_recount', 'adjust_stock',
            'approve_procurement', 'manage_procurement', 'record_purchases',
            'manage_pickings',
            'submit_cash', 'receive_cash',
            'count_stock', 'approve_stock_count',
            'view_store_settlement',
            'view_learn_page',
            'manage_stock_takes', 'map_aisles', 'manage_counters', 'manage_count_schedules',
            // What they can see. Profit is the owner's until a role is given it.
            'view_sales_totals', 'view_stock_value', 'view_other_branches',
            'export_sales', 'view_sync_rejections', 'view_monthly_statement',
            'record_past_handovers',
        ],
        'storekeeper' => [
            'view_products', 'view_any_products',
            'view_order_items', 'view_any_order_items',
            'access_pos',
            // Their own sales only, any date — the same scope as My Sales.
            'view_sales_history',
            'manage_inventory', 'perform_inventory_count',
            // Whoever is at the counter has to be able to take a repayment —
            // a customer settling up should never be told to come back when
            // the owner is in. Their view is scoped to their own store, and
            // writing a debt off remains the owner's decision alone.
            'view_customer_debts',
            // Same reasoning as the debt line above: the trader comes back on
            // the day he has sold, not on the day the owner is in.
            'manage_pickings',
            // Handing the day's takings over is the job, not a privilege.
            // receive_cash is deliberately not here: the whole value of the
            // record is that the two names on it belong to different people.
            'submit_cash',
            // Copying the paper cash book in. The owner confirms every entry,
            // so recording one settles nothing.
            'record_past_handovers',
            // Counting the shelf is the job too. approve_stock_count is
            // withheld for the same reason receive_cash is — a shortage on a
            // shelf you count is one you must not also sign off.
            'count_stock',
            'view_learn_page',
            // Stock Take counting, for the same reason. manage_stock_takes is
            // withheld: the approver must not be the counter.
            'perform_stock_takes',
        ],
        'member' => [
            'view_products', 'view_any_products',
            'view_learn_page',
        ],
        // Counters (people who count stock and have no use for the site) hold
        // this and nothing else; see StockTakeCounters.
        'counter' => [
            'perform_stock_takes',
        ],
    ];

    /**
     * Which default roles are supposed to hold a given permission.
     *
     * Exists so a targeted backfill can add one permission to the right roles
     * without going through seedFor(), which syncs a role back to the canonical
     * list and would throw away anything a vendor has deliberately changed on
     * their own Roles screen.
     *
     * @return array<int, string>
     */
    public static function rolesWith(string $permission): array
    {
        return array_keys(array_filter(
            self::ROLES,
            fn (array $permissions) => in_array($permission, $permissions, true),
        ));
    }

    /** Make sure this shop has the Counter role, without touching any other role it has changed. */
    public static function ensureCounterRole(Vendor $vendor): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $role = Role::firstOrCreate(['name' => 'counter', 'guard_name' => 'web', 'team_id' => $vendor->id]);

        if ($role->wasRecentlyCreated) {
            $role->syncPermissions(Permission::whereIn('name', self::ROLES['counter'])->where('guard_name', 'web')->get());
        }
    }

    public static function seedFor(Vendor $vendor): void
    {
        // Clear cached permissions so new roles are visible immediately
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (self::ROLES as $roleName => $permissionNames) {
            // Idempotent — skip if this vendor already has the role
            $role = Role::firstOrCreate([
                'name' => $roleName,
                'guard_name' => 'web',
                'team_id' => $vendor->id,
            ]);

            $permissions = Permission::whereIn('name', $permissionNames)
                ->where('guard_name', 'web')
                ->get();

            $role->syncPermissions($permissions);
        }
    }
}

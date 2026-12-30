<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;

class VendorPermissionsSeeder extends Seeder
{
    public function run(): void
    {
        $permissions = [
            // Products
            'view_products',
            'view_any_products',
            'create_products',
            'edit_products',
            'delete_products',
            'view_cost_price',
            // Bulk catalogue movement. Separate from edit_products because one
            // import can rewrite every product a vendor has, which is a bigger
            // act of trust than editing them one at a time.
            'import_products',
            'export_products',

            // Order Items
            'view_order_items',
            'view_any_order_items',
            'edit_order_items',

            // Vendors
            'view_vendor',
            'edit_vendor',

            // Team Members
            'view_team_members',
            'invite_team_members',
            'edit_team_members',
            'remove_team_members',

            // POS
            'access_pos',
            'void_sale',
            'process_return',
            'close_pos_session',
            // The till's full, any-date sales history. Separate from
            // access_pos so an owner can withdraw it without taking away
            // the quick My Sales list, which every cashier needs to reprint.
            'view_sales_history',

            // Inventory
            'manage_inventory',
            'perform_inventory_count',
            'authorize_recount',
            'adjust_stock',
            'view_inventory_reports',
            'view_restock_report',
            'view_audit_sessions',
            'view_activity_log',
            'view_customer_debts',
            // Customers. Looking a customer up and adding one at the till only
            // needs access_pos; these cover the panel. Deleting is separate
            // because it takes a customer out of every list and lookup.
            'manage_customers',
            'delete_customers',
            'approve_procurement',
            'manage_procurement',
            // The Purchase Terminal and Purchase History. Receiving there puts
            // stock on the shelf and sets cost prices in one step.
            'record_purchases',

            // Vendor Pickings
            //
            // Handing goods out and taking the money for them are one job: the
            // trader comes back on whatever day he has sold, and whoever is at
            // the counter has to be able to deal with him. Writing the loss off
            // is a separate permission granted to no role at all, which makes it
            // the owner's alone — hasVendorPermission() short-circuits true for
            // the owner, so nobody else can reach it however their role is cut.
            'manage_pickings',
            'write_off_picking',

            // Logistics & Delivery Messaging
            'manage_logistics',

            // Payouts
            'view_payouts',

            // Notification Settings
            'manage_notification_settings',

            // Financial Accounts
            'manage_financial_accounts',

            // Expenses
            'manage_expenses',

            // Financial Report
            'manage_financial_reports',

            // Cash handovers
            'submit_cash',
            'receive_cash',

            // Settlement stock counts. Split for the same reason the cash pair
            // is: whoever counts the shelf is usually the person a shortage
            // would be put to, so they must not also be the one who signs it
            // off and corrects the books.
            'count_stock',
            'approve_stock_count',

            // Seeing the settlement itself. Separate from the permissions that
            // act on it, because the page carries revenue, cost of goods,
            // margin and the branch's whole standing position — a cashier who
            // may hand cash over has no business reading any of that.
            'view_store_settlement',

            // Closing a period. Separate from confirming cash and separate
            // from anything that edits a sale or a debt, because a close is
            // what makes a period's figures final — somebody who can both
            // move the money and declare it settled is not being checked by
            // anybody.
            'close_store_period',

            // Reports Hub
            'view_reports_hub',

            // AI assistant. All three are granted to no default role — owner
            // only until a vendor hands them out. Also created by migration
            // 2026_11_07_200000 for existing installs.
            //   use_ai_assistant    — open the assistant at all
            //   view_ai_alerts      — see the assistant's "worth checking" alerts
            //   view_staff_activity — ask what other staff did
            'use_ai_assistant',
            'view_ai_alerts',
            'view_staff_activity',

            // Learn GadgetPlug (in-app tips). On every default role; a vendor
            // can take it away on the Roles screen. Also created, and granted
            // to existing roles, by migration 2026_11_12_100000.
            'view_learn_page',

            // Stock Take: counting a branch aisle by aisle while it sells.
            // Running it (plan, assign, approve, close) is split from doing
            // the counting for the same reason as count_stock and
            // approve_stock_count. Mapping which products sit in which aisle
            // is its own grant, so a trusted storekeeper can be given it
            // without being given the count.
            'manage_stock_takes',
            // Adding counters, resetting their codes and showing the sign-in QR,
            // apart from running the stock take itself.
            'manage_counters',
            // Count schedules (Phase 5): what each branch counts, how often and
            // in how many days. Its own page, so its own permission.
            'manage_count_schedules',
            // The history of approved count adjustments (Phase 5b). The
            // owner's; on no default role.
            'view_approved_adjustments',
            // What they can see (App\Support\Visibility).
            'view_profit', 'view_sales_totals', 'view_stock_value', 'view_other_branches',
            'perform_stock_takes',
            'map_aisles',

            // The shop sales export: every sale, payment line and item in a
            // period, for matching against the Moniepoint statements and the
            // cash count. Separate from view_inventory_reports because the
            // file leaves the building, and with it every figure on it.
            'export_sales',

            // Offline sales the server refused. Each one is a sale whose goods
            // left with nothing in the reports to show for it, so it is for the
            // people who reconcile a branch — but it carries the till's own copy
            // of every line and payment, which is not for every cashier.
            'view_sync_rejections',

            // The monthly store statement: sales, profit, cost of goods, cash
            // owed by named people, debtors and stock for one branch and month.
            'view_monthly_statement',

            // Copying handovers in from the paper cash book. Each one waits
            // for the owner to confirm it.
            'record_past_handovers',
        ];

        foreach ($permissions as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }
    }
}

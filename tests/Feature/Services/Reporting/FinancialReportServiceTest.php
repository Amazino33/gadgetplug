<?php

use App\Models\Category;
use App\Models\Expense;
use App\Models\FinancialAccount;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PosCustomer;
use App\Models\PosCustomerLedgerEntry;
use App\Models\PosSale;
use App\Models\PosSaleItem;
use App\Models\Procurement;
use App\Models\Product;
use App\Models\ProductStoreStock;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Vendor;
use App\Services\FinancialLedger;
use App\Services\Reporting\FinancialReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function reportVendor(): array
{
    $owner = User::factory()->create();
    $vendor = Vendor::create(['user_id' => $owner->id, 'name' => 'Report Store '.uniqid()]);
    $category = Category::create(['name' => 'Report Category '.uniqid()]);
    $product = Product::create([
        'vendor_id' => $vendor->id, 'category_id' => $category->id,
        'name' => 'Report Product', 'price' => 5000, 'cost_price' => 3000,
        'stock_quantity' => 20, 'status' => 'published',
    ]);

    return compact('owner', 'vendor', 'category', 'product');
}

function reportOrder(array $data, array $overrides = []): Order
{
    $order = Order::create(array_merge([
        'reference' => 'ORD-RPT-'.uniqid(),
        'customer_name' => 'Buyer', 'customer_email' => 'buyer@example.com',
        'customer_phone' => '08040000000', 'shipping_address' => 'Uyo',
        'total_amount' => 5000, 'status' => 'delivered', 'payment_method' => 'pay_on_delivery',
        'revenue_recognized_at' => now(),
    ], $overrides));

    OrderItem::create([
        'order_id' => $order->id, 'product_id' => $data['product']->id, 'vendor_id' => $data['vendor']->id,
        'quantity' => 1, 'unit_price' => 5000, 'unit_cost' => 3000,
    ]);

    return $order;
}

function reportPosSale(array $data, array $overrides = []): PosSale
{
    $sale = PosSale::create(array_merge([
        'reference' => 'POS-RPT-'.uniqid(),
        'vendor_id' => $data['vendor']->id,
        'cashier_id' => $data['owner']->id,
        'subtotal' => 5000, 'discount_amount' => 0, 'vat_amount' => 0, 'total' => 5000,
        'payment_method' => 'cash', 'amount_tendered' => 5000, 'change_given' => 0,
        'status' => 'completed', 'completed_at' => now(),
    ], $overrides));

    PosSaleItem::create([
        'pos_sale_id' => $sale->id, 'product_id' => $data['product']->id,
        'product_name' => $data['product']->name, 'unit_price' => 5000, 'unit_cost' => 3000,
        'quantity' => 1, 'discount_amount' => 0, 'total' => 5000,
    ]);

    return $sale;
}

test('a cancelled order never counts as revenue, even with items on it', function () {
    $data = reportVendor();
    reportOrder($data, ['status' => 'cancelled', 'revenue_recognized_at' => null]);

    $report = app(FinancialReportService::class)->report($data['vendor']->id, now()->subDay(), now()->addDay());

    expect($report['revenue'])->toBe(0.0)
        ->and($report['product_cost'])->toBe(0.0);
});

test('product cost uses the snapshotted unit_cost, not today\'s cost_price', function () {
    $data = reportVendor();
    $data['product']->update(['cost_price' => 9999]); // changed after the sale
    reportOrder($data); // unit_cost snapshotted at 3000 in the helper

    $report = app(FinancialReportService::class)->report($data['vendor']->id, now()->subDay(), now()->addDay());

    expect($report['product_cost'])->toBe(3000.0)
        ->and($report['cost_is_estimated'])->toBeFalse();
});

test('a line with no saved cost is reported as no-cost sales, never costed at today\'s price', function () {
    $data = reportVendor();
    $order = reportOrder($data);
    $order->items()->update(['unit_cost' => null]);
    $data['product']->update(['cost_price' => 3500]);

    $report = app(FinancialReportService::class)->report($data['vendor']->id, now()->subDay(), now()->addDay());

    // Not 3,500 from today's cost price, and not counted as pure profit either.
    expect($report['product_cost'])->toBe(0.0)
        ->and($report['no_cost_revenue'])->toBe($report['revenue'])
        ->and($report['net_profit'])->toBe(0.0)
        ->and($report['cost_is_estimated'])->toBeTrue();
});

test('a restock-heavy period is never a loss from procurement spend alone', function () {
    $data = reportVendor();
    $supplier = Supplier::create(['vendor_id' => $data['vendor']->id, 'name' => 'Supplier']);

    // A large procurement, fully paid — but procurement spend itself is never
    // a P&L line (unsold stock is inventory, not expense).
    Procurement::create([
        'vendor_id' => $data['vendor']->id, 'supplier_id' => $supplier->id, 'created_by' => $data['owner']->id,
        'status' => 'approved', 'total_cost' => 500000, 'amount_paid' => 500000,
        'payment_status' => 'full', 'payment_method' => 'bank_transfer',
    ]);

    $report = app(FinancialReportService::class)->report($data['vendor']->id, now()->subDay(), now()->addDay());

    expect($report['revenue'])->toBe(0.0)
        ->and($report['net_profit'])->toBe(0.0);
});

test('inbound logistics and outbound delivery each appear once, as their own lines, never inside product cost', function () {
    $data = reportVendor();
    $supplier = Supplier::create(['vendor_id' => $data['vendor']->id, 'name' => 'Supplier']);
    $account = FinancialAccount::where('vendor_id', $data['vendor']->id)->first();

    $procurement = Procurement::create([
        'vendor_id' => $data['vendor']->id, 'supplier_id' => $supplier->id, 'created_by' => $data['owner']->id,
        'status' => 'approved', 'total_cost' => 10000, 'amount_paid' => 10000,
        'payment_status' => 'full', 'payment_method' => 'cash',
    ]);
    $procurement->legs()->create([
        'route_label' => 'Supplier to store', 'amount' => 1500, 'sort_order' => 0,
        'financial_account_id' => $account->id, 'posted_at' => now(),
    ]);

    $order = reportOrder($data);
    $order->update(['delivery_cost' => 800, 'financial_account_id' => $account->id, 'posted_at' => now()]);

    $report = app(FinancialReportService::class)->report($data['vendor']->id, now()->subDay(), now()->addDay());

    expect($report['inbound_logistics'])->toBe(1500.0)
        ->and($report['outbound_delivery'])->toBe(800.0)
        ->and($report['product_cost'])->toBe(3000.0) // unchanged by either logistics figure
        ->and($report['net_profit'])->toBe(5000.0 - 3000.0 - 1500.0 - 800.0);
});

test('expense categories each contribute their own line, filtered by when they were posted, not incurred', function () {
    $data = reportVendor();
    $account = FinancialAccount::where('vendor_id', $data['vendor']->id)->first();

    Expense::create([
        'vendor_id' => $data['vendor']->id, 'category' => 'advertising', 'amount' => 2000,
        'incurred_at' => now()->subWeeks(3)->toDateString(), // incurred outside the range...
        'financial_account_id' => $account->id, 'posted_at' => now(), // ...but posted inside it
    ]);
    Expense::create([
        'vendor_id' => $data['vendor']->id, 'category' => 'logistics_other', 'amount' => 1200,
        'incurred_at' => now()->toDateString(), 'financial_account_id' => $account->id, 'posted_at' => now(),
    ]);
    Expense::create([
        'vendor_id' => $data['vendor']->id, 'category' => 'other', 'amount' => 900,
        'incurred_at' => now()->toDateString(), 'financial_account_id' => $account->id, 'posted_at' => now(),
    ]);
    // Never posted — must not count at all, cash-basis.
    Expense::create([
        'vendor_id' => $data['vendor']->id, 'category' => 'other', 'amount' => 50000,
        'incurred_at' => now()->toDateString(),
    ]);

    $report = app(FinancialReportService::class)->report($data['vendor']->id, now()->subDay(), now()->addDay());

    expect($report['advertising'])->toBe(2000.0)
        ->and($report['other_logistics'])->toBe(1200.0)
        ->and($report['other_expenses'])->toBe(900.0);
});

test('bank and cash balances match the ledger\'s own derived math', function () {
    $data = reportVendor();
    $bank = FinancialAccount::where('vendor_id', $data['vendor']->id)->where('type', 'bank')->first();
    $bank->update(['opening_balance' => 10000]);
    FinancialLedger::postEntry($bank, 'in', 3000, description: 'Manual credit');
    FinancialLedger::postEntry($bank, 'out', 500, description: 'Manual debit');

    $report = app(FinancialReportService::class)->report($data['vendor']->id, now()->subDay(), now()->addDay());

    expect($report['balances']['bank'])->toBe($bank->fresh()->balance())
        ->and($report['balances']['bank'])->toBe(12500.0)
        ->and($report['balances']['total_liquid'])->toBe($report['balances']['bank'] + $report['balances']['cash']);
});

test('date range boundaries are inclusive on both ends', function () {
    $data = reportVendor();

    reportOrder($data, ['revenue_recognized_at' => now()->startOfDay()]);
    reportOrder($data, ['revenue_recognized_at' => now()->endOfDay()]);
    reportOrder($data, ['revenue_recognized_at' => now()->subDays(2)]); // outside range

    $report = app(FinancialReportService::class)->report(
        $data['vendor']->id,
        now()->startOfDay(),
        now()->endOfDay(),
    );

    expect($report['revenue'])->toBe(10000.0); // two in-range orders, not the third
});

test('inventory value is stock quantity times cost price, and initial capital surfaces in balances', function () {
    $data = reportVendor();
    $data['vendor']->update(['initial_capital' => 250000]);
    $data['product']->update(['stock_quantity' => 20, 'cost_price' => 3000]);

    $report = app(FinancialReportService::class)->report($data['vendor']->id, now()->subDay(), now()->addDay());

    expect($report['balances']['inventory_value'])->toBe(60000.0)
        ->and($report['balances']['initial_capital'])->toBe(250000.0);
});

test('each vendor\'s report only reflects its own data', function () {
    $dataA = reportVendor();
    $dataB = reportVendor();
    reportOrder($dataA);
    reportOrder($dataB);
    reportOrder($dataB);

    $reportA = app(FinancialReportService::class)->report($dataA['vendor']->id, now()->subDay(), now()->addDay());
    $reportB = app(FinancialReportService::class)->report($dataB['vendor']->id, now()->subDay(), now()->addDay());

    expect($reportA['revenue'])->toBe(5000.0)
        ->and($reportB['revenue'])->toBe(10000.0);
});

// ─── POS sales count as revenue too ──────────────────────────────────

test('POS sales count as revenue alongside online orders', function () {
    $data = reportVendor();
    reportOrder($data);
    reportPosSale($data);

    $report = app(FinancialReportService::class)->report($data['vendor']->id, now()->subDay(), now()->addDay());

    expect($report['revenue'])->toBe(10000.0)
        ->and($report['product_cost'])->toBe(6000.0);
});

test('a voided POS sale never counts as revenue', function () {
    $data = reportVendor();
    reportPosSale($data, ['status' => 'voided']);

    $report = app(FinancialReportService::class)->report($data['vendor']->id, now()->subDay(), now()->addDay());

    expect($report['revenue'])->toBe(0.0);
});

// The sale's own row is never rewritten by a return — the reversal is a
// separate contra entry keyed to the PosReturn, so it lands in the period the
// goods actually came back (see PosReturnsRevenueTest). The status alone
// therefore changes nothing here; it is the return record that reverses the
// money. A 'refunded' status with no return row behind it cannot arise from
// the app — processReturn writes both together — so this only pins down that
// the status is not itself the trigger.
test('the refunded status alone does not reverse a sale — the return record is what does', function () {
    $data = reportVendor();
    reportPosSale($data, ['status' => 'refunded']);

    $report = app(FinancialReportService::class)->report($data['vendor']->id, now()->subDay(), now()->addDay());

    expect($report['revenue'])->toBe(5000.0);
});

test('a POS sale outside the range is excluded, filtered by completed_at', function () {
    $data = reportVendor();
    reportPosSale($data, ['completed_at' => now()->subDays(5)]);

    $report = app(FinancialReportService::class)->report($data['vendor']->id, now()->subDay(), now()->addDay());

    expect($report['revenue'])->toBe(0.0);
});

// Revenue used to be summed from pos_sale_items, which only ever reaches the
// subtotal — so a discount applied to the whole cart was taken off what the
// customer paid but never off what the business reported earning.

test('a cart-level discount comes off revenue', function () {
    $data = reportVendor();
    reportPosSale($data, [
        'subtotal' => 5000, 'discount_amount' => 1000,
        'discount_scope' => 'cart', 'discount_type' => 'fixed',
        'vat_amount' => 0, 'total' => 4000, 'amount_tendered' => 4000,
    ]);

    $report = app(FinancialReportService::class)->report($data['vendor']->id, now()->subDay(), now()->addDay());

    expect($report['revenue'])->toBe(4000.0);
});

test('a line discount and a cart discount are each applied exactly once', function () {
    $data = reportVendor();

    // 5,000 list, 500 off the line, then 1,000 off the cart.
    $sale = reportPosSale($data, [
        'subtotal' => 4500, 'discount_amount' => 1000,
        'discount_scope' => 'cart', 'discount_type' => 'fixed',
        'vat_amount' => 0, 'total' => 3500, 'amount_tendered' => 3500,
    ]);
    $sale->items()->update(['discount_amount' => 500, 'total' => 4500]);

    $report = app(FinancialReportService::class)->report($data['vendor']->id, now()->subDay(), now()->addDay());

    expect($report['revenue'])->toBe(3500.0);
});

test('VAT is never counted as revenue', function () {
    $data = reportVendor();
    reportPosSale($data, [
        'subtotal' => 5000, 'discount_amount' => 0,
        'vat_amount' => 375, 'total' => 5375, 'amount_tendered' => 5375,
    ]);

    $report = app(FinancialReportService::class)->report($data['vendor']->id, now()->subDay(), now()->addDay());

    // The goods earned 5,000. The 375 is the government's, not the vendor's.
    expect($report['revenue'])->toBe(5000.0);
});

test('a POS line with no saved cost is reported as no-cost sales, never costed at today\'s price', function () {
    $data = reportVendor();
    $sale = reportPosSale($data);
    // As a line saved before cost and profit were stored with it.
    $sale->items()->update(['unit_cost' => null, 'net_total' => null, 'line_cost' => null, 'line_profit' => null, 'cost_source' => null]);
    $data['product']->update(['cost_price' => 3500]);

    $report = app(FinancialReportService::class)->report($data['vendor']->id, now()->subDay(), now()->addDay());

    expect($report['product_cost'])->toBe(0.0)
        ->and($report['no_cost_revenue'])->toBe($report['revenue'])
        ->and($report['net_profit'])->toBe(0.0)
        ->and($report['cost_is_estimated'])->toBeTrue();
});

// Goods with no cost recorded are valued at nothing, which is the only safe
// number to put in a total — but the report used to present that silently, so
// an incomplete figure looked like a finished one.

test('inventory value flags itself as partial when a stocked product has no cost', function () {
    $data = reportVendor();
    $data['product']->update(['cost_price' => null, 'stock_quantity' => 20]);

    $balances = app(FinancialReportService::class)
        ->report($data['vendor']->id, now()->subDay(), now()->addDay())['balances'];

    expect($balances['inventory_value'])->toBe(0.0)
        ->and($balances['inventory_cost_is_partial'])->toBeTrue()
        ->and($balances['inventory_missing_cost_count'])->toBe(1)
        ->and($balances['inventory_missing_cost_units'])->toBe(20);
});

test('a fully costed catalogue is never flagged as partial', function () {
    $data = reportVendor();
    $data['product']->update(['cost_price' => 3000, 'stock_quantity' => 20]);

    $balances = app(FinancialReportService::class)
        ->report($data['vendor']->id, now()->subDay(), now()->addDay())['balances'];

    expect($balances['inventory_value'])->toBe(60000.0)
        ->and($balances['inventory_cost_is_partial'])->toBeFalse();
});

test('a product with no cost but no stock either is not flagged', function () {
    $data = reportVendor();

    // The branch's own row is the stock, not products.stock_quantity — that
    // column is a mirror ProductStoreStockObserver derives, so writing to it
    // directly empties nothing. Clearing the row is what actually empties the
    // shelf, and only then is there nothing left to flag as uncosted.
    $data['product']->update(['cost_price' => null]);
    ProductStoreStock::where('product_id', $data['product']->id)
        ->update(['quantity' => 0]);

    $balances = app(FinancialReportService::class)
        ->report($data['vendor']->id, now()->subDay(), now()->addDay())['balances'];

    expect($balances['inventory_cost_is_partial'])->toBeFalse();
});

// A credit sale is revenue the moment the goods leave, so the money it earned
// has to be visible somewhere until it is collected. Without this line it sat
// nowhere: not in the bank, not in cash, and no longer in stock.

test('what customers owe on credit shows as its own balance', function () {
    $data = reportVendor();
    $customer = PosCustomer::create([
        'vendor_id' => $data['vendor']->id, 'name' => 'Ada', 'phone' => '0803'.random_int(1000000, 9999999),
    ]);

    PosCustomerLedgerEntry::create([
        'pos_customer_id' => $customer->id, 'vendor_id' => $data['vendor']->id,
        'direction' => PosCustomerLedgerEntry::DIRECTION_CHARGE,
        'amount' => 50000, 'occurred_at' => now()->toDateString(), 'description' => 'Credit sale',
    ]);

    $balances = app(FinancialReportService::class)
        ->report($data['vendor']->id, now()->subDay(), now()->addDay())['balances'];

    expect($balances['customer_debt'])->toBe(50000.0);
});

test('a repayment reduces what customers owe', function () {
    $data = reportVendor();
    $customer = PosCustomer::create([
        'vendor_id' => $data['vendor']->id, 'name' => 'Ada', 'phone' => '0803'.random_int(1000000, 9999999),
    ]);

    PosCustomerLedgerEntry::create([
        'pos_customer_id' => $customer->id, 'vendor_id' => $data['vendor']->id,
        'direction' => PosCustomerLedgerEntry::DIRECTION_CHARGE,
        'amount' => 50000, 'occurred_at' => now()->toDateString(),
    ]);
    PosCustomerLedgerEntry::create([
        'pos_customer_id' => $customer->id, 'vendor_id' => $data['vendor']->id,
        'direction' => PosCustomerLedgerEntry::DIRECTION_PAYMENT,
        'amount' => -20000, 'occurred_at' => now()->toDateString(),
    ]);

    $balances = app(FinancialReportService::class)
        ->report($data['vendor']->id, now()->subDay(), now()->addDay())['balances'];

    expect($balances['customer_debt'])->toBe(30000.0);
});

test('debt owed is reported as of the end of the period, not as of today', function () {
    $data = reportVendor();
    $customer = PosCustomer::create([
        'vendor_id' => $data['vendor']->id, 'name' => 'Ada', 'phone' => '0803'.random_int(1000000, 9999999),
    ]);

    // Charged today, repaid a week from now.
    PosCustomerLedgerEntry::create([
        'pos_customer_id' => $customer->id, 'vendor_id' => $data['vendor']->id,
        'direction' => PosCustomerLedgerEntry::DIRECTION_CHARGE,
        'amount' => 50000, 'occurred_at' => now()->toDateString(),
    ]);
    PosCustomerLedgerEntry::create([
        'pos_customer_id' => $customer->id, 'vendor_id' => $data['vendor']->id,
        'direction' => PosCustomerLedgerEntry::DIRECTION_PAYMENT,
        'amount' => -50000, 'occurred_at' => now()->addWeek()->toDateString(),
    ]);

    $service = app(FinancialReportService::class);

    // Looking at this week, the debt is still outstanding.
    expect($service->report($data['vendor']->id, now()->subDay(), now()->addDay())['balances']['customer_debt'])
        ->toBe(50000.0);

    // Looking far enough ahead to include the repayment, it is settled.
    expect($service->report($data['vendor']->id, now()->subDay(), now()->addWeeks(2))['balances']['customer_debt'])
        ->toBe(0.0);
});

test('one vendor never sees another vendor\'s customer debt', function () {
    $data = reportVendor();
    $other = reportVendor();

    $customer = PosCustomer::create([
        'vendor_id' => $other['vendor']->id, 'name' => 'Ada', 'phone' => '0803'.random_int(1000000, 9999999),
    ]);
    PosCustomerLedgerEntry::create([
        'pos_customer_id' => $customer->id, 'vendor_id' => $other['vendor']->id,
        'direction' => PosCustomerLedgerEntry::DIRECTION_CHARGE,
        'amount' => 50000, 'occurred_at' => now()->toDateString(),
    ]);

    $balances = app(FinancialReportService::class)
        ->report($data['vendor']->id, now()->subDay(), now()->addDay())['balances'];

    expect($balances['customer_debt'])->toBe(0.0);
});

<?php

use App\Models\Category;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PosCustomer;
use App\Models\PosCustomerLedgerEntry;
use App\Models\PosDebtPayment;
use App\Models\PosReturn;
use App\Models\PosSale;
use App\Models\PosSaleItem;
use App\Models\PosSalePayment;
use App\Models\Product;
use App\Models\User;
use App\Models\Vendor;
use App\Services\Reporting\SalesReportService;
use App\Support\Pos\BusinessDate;
use Carbon\CarbonImmutable;

function makeReportVendor(string $name): array
{
    $owner = User::factory()->create();
    $vendor = Vendor::create(['user_id' => $owner->id, 'name' => $name, 'online_sales_enabled' => true]);
    $category = Category::firstOrCreate(['name' => 'Reporting Test Category']);

    $product = Product::create([
        'vendor_id' => $vendor->id,
        'category_id' => $category->id,
        'name' => $name.' Widget',
        'sku' => 'SKU-'.Str::random(6),
        'price' => 1000,
        'cost_price' => 600,
        'stock_quantity' => 100,
        'status' => 'published',
        'published_at' => now(),
    ]);

    return compact('owner', 'vendor', 'product');
}

function makePosSale(array $ctx, float $unitPrice, float $unitCost, int $qty, ?CarbonImmutable $at = null, array $over = []): PosSale
{
    $at ??= CarbonImmutable::now();
    $subtotal = $unitPrice * $qty;

    $sale = PosSale::create($over + [
        'reference' => 'POS-'.Str::random(10),
        'vendor_id' => $ctx['vendor']->id,
        'cashier_id' => $ctx['owner']->id,
        'subtotal' => $subtotal,
        'discount_amount' => 0,
        // VAT is deliberately non-zero: revenue must exclude it.
        'vat_amount' => round($subtotal * 0.075, 2),
        'total' => $subtotal + round($subtotal * 0.075, 2),
        'payment_method' => 'cash',
        'status' => 'completed',
        'completed_at' => $at,
    ]);

    PosSaleItem::create([
        'pos_sale_id' => $sale->id,
        'product_id' => $ctx['product']->id,
        'product_name' => $ctx['product']->name,
        'unit_price' => $unitPrice,
        'unit_cost' => $unitCost,
        'quantity' => $qty,
        'discount_amount' => 0,
        'total' => $subtotal,
    ]);

    return $sale;
}

// A Paystack order at $status. Paid and onward, its revenue is recorded (as
// the status service does at payment) — that, not the status, is what makes it
// a sale in the report.
function makeOnlineOrder(array $ctx, float $unitPrice, float $unitCost, int $qty, string $status = 'paid', string $method = 'paystack', ?CarbonImmutable $recordedAt = null): Order
{
    $recorded = $recordedAt ?? (
        $method === 'paystack' && in_array($status, ['paid', 'packed', 'shipped', 'delivered'], true) ? CarbonImmutable::now() : null
    );

    $order = Order::create([
        'user_id' => $ctx['owner']->id,
        'reference' => 'GP-'.Str::random(10),
        'customer_name' => 'Test Buyer',
        'customer_email' => 'buyer@example.com',
        'customer_phone' => '08010000000',
        'shipping_address' => 'Uyo',
        'total_amount' => $unitPrice * $qty,
        'status' => $status,
        'payment_method' => $method,
        'revenue_recognized_at' => $recorded,
    ]);

    OrderItem::create([
        'order_id' => $order->id,
        'product_id' => $ctx['product']->id,
        'vendor_id' => $ctx['vendor']->id,
        'quantity' => $qty,
        'unit_price' => $unitPrice,
        'unit_cost' => $unitCost,
    ]);

    return $order;
}

it('counts POS sales, which the dashboard previously ignored entirely', function () {
    $ctx = makeReportVendor('Pos Only Store');
    makePosSale($ctx, unitPrice: 1000, unitCost: 600, qty: 3);

    $summary = app(SalesReportService::class)->summary(
        $ctx['vendor']->id,
        CarbonImmutable::now()->subDay(),
        CarbonImmutable::now()->addDay(),
    );

    // 3 x 1000 = 3000 revenue, excluding the 7.5% VAT on top of it
    expect($summary['revenue'])->toEqualWithDelta(3000.0, 0.01)
        ->and($summary['profit'])->toEqualWithDelta(3000.0 - 1800.0, 0.01)
        ->and($summary['orders'])->toBe(1)
        ->and($summary['units'])->toBe(3);
});

it('adds online and POS revenue together', function () {
    $ctx = makeReportVendor('Both Channels Store');
    makePosSale($ctx, unitPrice: 1000, unitCost: 600, qty: 2);     // 2000 rev / 1200 cost
    makeOnlineOrder($ctx, unitPrice: 1500, unitCost: 900, qty: 2); // 3000 rev / 1800 cost

    $summary = app(SalesReportService::class)->summary(
        $ctx['vendor']->id,
        CarbonImmutable::now()->subDay(),
        CarbonImmutable::now()->addDay(),
    );

    expect($summary['revenue'])->toEqualWithDelta(5000.0, 0.01)
        ->and($summary['profit'])->toEqualWithDelta(2000.0, 0.01)
        ->and($summary['online_revenue'])->toEqualWithDelta(3000.0, 0.01)
        ->and($summary['pos_revenue'])->toEqualWithDelta(2000.0, 0.01);
});

it('never counts another store\'s sales', function () {
    $mine = makeReportVendor('My Store');
    $theirs = makeReportVendor('Their Store');

    makePosSale($mine, unitPrice: 1000, unitCost: 600, qty: 1);
    makePosSale($theirs, unitPrice: 9999, unitCost: 100, qty: 5);
    makeOnlineOrder($theirs, unitPrice: 9999, unitCost: 100, qty: 5);

    $summary = app(SalesReportService::class)->summary(
        $mine['vendor']->id,
        CarbonImmutable::now()->subDay(),
        CarbonImmutable::now()->addDay(),
    );

    expect($summary['revenue'])->toEqualWithDelta(1000.0, 0.01);
});

it('excludes unpaid orders and voided POS sales', function () {
    $ctx = makeReportVendor('Unpaid Store');

    makeOnlineOrder($ctx, unitPrice: 5000, unitCost: 100, qty: 1, status: 'pending');
    voidSaleInTest(makePosSale($ctx, unitPrice: 4000, unitCost: 100, qty: 1));

    $summary = app(SalesReportService::class)->summary(
        $ctx['vendor']->id,
        CarbonImmutable::now()->subDay(),
        CarbonImmutable::now()->addDay(),
    );

    expect($summary['revenue'])->toEqualWithDelta(0.0, 0.01)
        ->and($summary['orders'])->toBe(0);
});

it('respects the date range', function () {
    $ctx = makeReportVendor('Range Store');

    makePosSale($ctx, unitPrice: 1000, unitCost: 600, qty: 1, at: CarbonImmutable::now());
    makePosSale($ctx, unitPrice: 7000, unitCost: 600, qty: 1, at: CarbonImmutable::now()->subDays(10));

    $summary = app(SalesReportService::class)->summary(
        $ctx['vendor']->id,
        CarbonImmutable::now()->subDay(),
        CarbonImmutable::now()->addDay(),
    );

    // Only the recent sale falls inside the window
    expect($summary['revenue'])->toEqualWithDelta(1000.0, 0.01);
});

it('reports a line with no saved cost as no-cost sales rather than guessing its profit', function () {
    $ctx = makeReportVendor('Legacy Store');

    // A row written before cost was saved with each sale.
    makePosSale($ctx, unitPrice: 1000, unitCost: 600, qty: 1);
    PosSaleItem::query()->update(['unit_cost' => null, 'net_total' => null, 'line_cost' => null, 'line_profit' => null, 'cost_source' => null]);

    $summary = app(SalesReportService::class)->summary(
        $ctx['vendor']->id,
        CarbonImmutable::now()->subDay(),
        CarbonImmutable::now()->addDay(),
    );

    // Not 400 from today's cost price, not 1,000 as if it were free: left out
    // of profit and shown as sales with no cost until sales:backfill-cost runs.
    expect($summary['profit'])->toEqualWithDelta(0.0, 0.01)
        ->and($summary['no_cost_revenue'])->toEqualWithDelta(1000.0, 0.01)
        ->and($summary['cost_is_estimated'])->toBeTrue();
});

it('reports top products across both channels', function () {
    $ctx = makeReportVendor('Top Store');
    makePosSale($ctx, unitPrice: 1000, unitCost: 600, qty: 2);
    makeOnlineOrder($ctx, unitPrice: 1000, unitCost: 600, qty: 3);

    $top = app(SalesReportService::class)->topProducts(
        $ctx['vendor']->id,
        CarbonImmutable::now()->subDay(),
        CarbonImmutable::now()->addDay(),
    );

    // The same product sold on both channels collapses into one ranked row
    expect($top)->toHaveCount(1)
        ->and($top->first()['units'])->toBe(5)
        ->and($top->first()['revenue'])->toEqualWithDelta(5000.0, 0.01);
});

it('breaks POS sales down by cashier, not just a store-wide total', function () {
    $ctx = makeReportVendor('Cashier Breakdown Store');
    $cashierB = User::factory()->create(['name' => 'Cashier B']);

    makePosSale($ctx, unitPrice: 1000, unitCost: 600, qty: 2); // rung up by $ctx['owner']

    $saleByB = PosSale::create([
        'reference' => 'POS-'.Str::random(10),
        'vendor_id' => $ctx['vendor']->id,
        'cashier_id' => $cashierB->id,
        'subtotal' => 3000,
        'vat_amount' => 0,
        'total' => 3000,
        'payment_method' => 'cash',
        'status' => 'completed',
        'completed_at' => CarbonImmutable::now(),
    ]);
    PosSaleItem::create([
        'pos_sale_id' => $saleByB->id,
        'product_id' => $ctx['product']->id,
        'product_name' => $ctx['product']->name,
        'unit_price' => 1500,
        'quantity' => 2,
        'total' => 3000,
    ]);

    $breakdown = app(SalesReportService::class)->cashierBreakdown(
        $ctx['vendor']->id,
        CarbonImmutable::now()->subDay(),
        CarbonImmutable::now()->addDay(),
    )->keyBy('cashier_name');

    expect($breakdown)->toHaveCount(2)
        ->and($breakdown[$ctx['owner']->name]['revenue'])->toEqualWithDelta(2000.0, 0.01)
        ->and($breakdown['Cashier B']['revenue'])->toEqualWithDelta(3000.0, 0.01)
        ->and($breakdown['Cashier B']['orders'])->toBe(1);
});

it('excludes voided sales from the cashier breakdown', function () {
    $ctx = makeReportVendor('Voided Cashier Store');
    voidSaleInTest(makePosSale($ctx, unitPrice: 1000, unitCost: 600, qty: 1));

    $breakdown = app(SalesReportService::class)->cashierBreakdown(
        $ctx['vendor']->id,
        CarbonImmutable::now()->subDay(),
        CarbonImmutable::now()->addDay(),
    );

    expect($breakdown)->toBeEmpty();
});

it('reports online order counts by status, including ones not yet earning revenue', function () {
    $ctx = makeReportVendor('Status Breakdown Store');
    makeOnlineOrder($ctx, unitPrice: 1000, unitCost: 600, qty: 1, status: 'paid');
    makeOnlineOrder($ctx, unitPrice: 1000, unitCost: 600, qty: 1, status: 'confirmed');
    makeOnlineOrder($ctx, unitPrice: 1000, unitCost: 600, qty: 1, status: 'confirmed');
    makeOnlineOrder($ctx, unitPrice: 1000, unitCost: 600, qty: 1, status: 'cancelled');

    $breakdown = app(SalesReportService::class)->onlineOrderStatusBreakdown(
        $ctx['vendor']->id,
        CarbonImmutable::now()->subDay(),
        CarbonImmutable::now()->addDay(),
    );

    expect($breakdown)->toBe(['paid' => 1, 'confirmed' => 2, 'cancelled' => 1]);
});

// ── Counted when the revenue is recorded, not by status ──────────────────────

it('counts a paid order while it is packed or with the rider', function () {
    $ctx = makeReportVendor('In Transit Store');
    makeOnlineOrder($ctx, unitPrice: 2000, unitCost: 1000, qty: 1, status: 'packed');
    makeOnlineOrder($ctx, unitPrice: 3000, unitCost: 1000, qty: 1, status: 'shipped');

    $summary = app(SalesReportService::class)->summary($ctx['vendor']->id, CarbonImmutable::now()->subDay(), CarbonImmutable::now()->addDay());

    expect($summary['revenue'])->toEqualWithDelta(5000.0, 0.01)
        ->and($summary['orders'])->toBe(2);
});

it('does not count a delivered pay-on-delivery order until its payment is recorded, then counts it on that date', function () {
    $ctx = makeReportVendor('POD Store');
    makeOnlineOrder($ctx, unitPrice: 4000, unitCost: 1000, qty: 1, status: 'delivered', method: 'pay_on_delivery');

    $from = CarbonImmutable::now()->subDays(10);
    $to = CarbonImmutable::now()->addDay();

    expect(app(SalesReportService::class)->summary($ctx['vendor']->id, $from, $to)['revenue'])->toEqualWithDelta(0.0, 0.01);

    // Placed long ago, paid for today: it belongs to today.
    $old = makeOnlineOrder($ctx, unitPrice: 6000, unitCost: 1000, qty: 1, status: 'delivered', method: 'pay_on_delivery', recordedAt: CarbonImmutable::now());
    $old->forceFill(['created_at' => now()->subDays(60)])->saveQuietly();

    $summary = app(SalesReportService::class)->summary($ctx['vendor']->id, $from, $to);
    $series = app(SalesReportService::class)->dailySeries($ctx['vendor']->id, $from, $to);

    expect($summary['revenue'])->toEqualWithDelta(6000.0, 0.01)
        ->and(array_sum($series['revenue']))->toEqualWithDelta(6000.0, 0.01);
});

it('leaves out a sale that was cancelled after its revenue was recorded', function () {
    $ctx = makeReportVendor('Cancelled After Paid Store');
    makeOnlineOrder($ctx, unitPrice: 5000, unitCost: 1000, qty: 1, status: 'cancelled', recordedAt: CarbonImmutable::now());

    $summary = app(SalesReportService::class)->summary($ctx['vendor']->id, CarbonImmutable::now()->subDay(), CarbonImmutable::now()->addDay());

    expect($summary['revenue'])->toEqualWithDelta(0.0, 0.01)
        ->and(app(SalesReportService::class)->topProducts($ctx['vendor']->id, CarbonImmutable::now()->subDay(), CarbonImmutable::now()->addDay()))->toBeEmpty();
});

it('counts a wallet purchase as a sale at its payment', function () {
    $ctx = makeReportVendor('Wallet Sale Store');
    makeOnlineOrder($ctx, unitPrice: 2500, unitCost: 1000, qty: 2, status: 'confirmed', method: 'wallet', recordedAt: CarbonImmutable::now());

    expect(app(SalesReportService::class)->summary($ctx['vendor']->id, CarbonImmutable::now()->subDay(), CarbonImmutable::now()->addDay())['revenue'])
        ->toEqualWithDelta(5000.0, 0.01);
});

it('breaks shop takings down by how the customer paid, splitting split sales into their legs', function () {
    $ctx = makeReportVendor('Tender Store');

    // 1075 each, VAT included: what actually changed hands.
    makePosSale($ctx, unitPrice: 1000, unitCost: 600, qty: 1);
    makePosSale($ctx, unitPrice: 1000, unitCost: 600, qty: 1, over: ['payment_method' => 'card']);
    makePosSale($ctx, unitPrice: 1000, unitCost: 600, qty: 1, over: ['payment_method' => 'debt']);

    // 2150 owed, paid 1000 by transfer and 1200 in cash, so 50 change back in cash.
    $split = makePosSale($ctx, unitPrice: 1000, unitCost: 600, qty: 2, over: [
        'payment_method' => 'split', 'amount_tendered' => 2200, 'change_given' => 50,
    ]);
    PosSalePayment::create(['pos_sale_id' => $split->id, 'method' => 'bank_transfer', 'amount' => 1000]);
    PosSalePayment::create(['pos_sale_id' => $split->id, 'method' => 'cash', 'amount' => 1200]);

    $payments = app(SalesReportService::class)->paymentBreakdown(
        $ctx['vendor']->id,
        CarbonImmutable::now()->subDay(),
        CarbonImmutable::now()->addDay(),
    );

    expect($payments['sales'])->toBe([
        'cash' => 1075.0 + 1150.0,
        'card' => 1075.0,
        'bank_transfer' => 1000.0,
        'debt' => 1075.0,
    ])
        ->and($payments['refunds'])->toBe([])
        ->and($payments['repayments'])->toBe(['cash' => 0.0, 'card' => 0.0, 'bank_transfer' => 0.0]);
});

it('takes split-sale change off the cash once, even with two cash legs', function () {
    $ctx = makeReportVendor('Two Cash Legs Store');

    // 2150 owed, paid 1000 + 1000 in cash and 200 by card: 50 change back in cash.
    $split = makePosSale($ctx, unitPrice: 1000, unitCost: 600, qty: 2, over: [
        'payment_method' => 'split', 'amount_tendered' => 2200, 'change_given' => 50,
    ]);
    PosSalePayment::create(['pos_sale_id' => $split->id, 'method' => 'cash', 'amount' => 1000]);
    PosSalePayment::create(['pos_sale_id' => $split->id, 'method' => 'cash', 'amount' => 1000]);
    PosSalePayment::create(['pos_sale_id' => $split->id, 'method' => 'card', 'amount' => 200]);

    $service = app(SalesReportService::class);
    $from = CarbonImmutable::now()->subDay();
    $to = CarbonImmutable::now()->addDay();

    expect($service->paymentBreakdown($ctx['vendor']->id, $from, $to)['sales'])->toBe([
        'cash' => 1950.0,
        'card' => 200.0,
        'bank_transfer' => 0.0,
        'debt' => 0.0,
    ]);
});

it('reports refunds and debt repayments beside the tenders without netting them in', function () {
    $ctx = makeReportVendor('Refund Tender Store');
    $sale = makePosSale($ctx, unitPrice: 1000, unitCost: 600, qty: 2);

    PosReturn::create([
        'reference' => 'RET-'.Str::random(8),
        'vendor_id' => $ctx['vendor']->id,
        'original_sale_id' => $sale->id,
        'cashier_id' => $ctx['owner']->id,
        'return_items' => [],
        'refund_amount' => 500,
        'refund_method' => 'bank_transfer',
    ]);

    $customer = PosCustomer::create(['vendor_id' => $ctx['vendor']->id, 'name' => 'Ada Obi', 'phone' => '08031234567']);
    PosDebtPayment::create([
        'pos_customer_id' => $customer->id,
        'vendor_id' => $ctx['vendor']->id,
        'collected_by' => $ctx['owner']->id,
        'pos_customer_ledger_entry_id' => PosCustomerLedgerEntry::create([
            'pos_customer_id' => $customer->id, 'vendor_id' => $ctx['vendor']->id,
            'direction' => 'payment', 'amount' => -3000, 'occurred_at' => BusinessDate::today(),
        ])->id,
        'method' => 'card',
        'amount' => 3000,
        'collected_at' => BusinessDate::today(),
    ]);

    $payments = app(SalesReportService::class)->paymentBreakdown(
        $ctx['vendor']->id,
        CarbonImmutable::now()->subDay(),
        CarbonImmutable::now()->addDay(),
    );

    expect($payments['sales']['cash'])->toBe(2150.0)
        ->and($payments['refunds'])->toBe(['bank_transfer' => 500.0])
        ->and($payments['repayments'])->toBe(['cash' => 0.0, 'card' => 3000.0, 'bank_transfer' => 0.0]);
});

it('gives payment methods a day at a time, on the Lagos clock, adding up to the period total', function () {
    $ctx = makeReportVendor('Daily Tender Store');
    $service = app(SalesReportService::class);

    // 23:30 UTC on the 3rd is 00:30 on the 4th in Lagos, so it is the 4th's takings.
    makePosSale($ctx, unitPrice: 1000, unitCost: 600, qty: 1, at: CarbonImmutable::parse('2026-10-03 10:00', 'UTC'));
    makePosSale($ctx, unitPrice: 1000, unitCost: 600, qty: 1, at: CarbonImmutable::parse('2026-10-03 23:30', 'UTC'), over: ['payment_method' => 'card']);

    $split = makePosSale($ctx, unitPrice: 1000, unitCost: 600, qty: 2, at: CarbonImmutable::parse('2026-10-04 12:00', 'UTC'), over: [
        'payment_method' => 'split', 'amount_tendered' => 2200, 'change_given' => 50,
    ]);
    PosSalePayment::create(['pos_sale_id' => $split->id, 'method' => 'bank_transfer', 'amount' => 1000]);
    PosSalePayment::create(['pos_sale_id' => $split->id, 'method' => 'cash', 'amount' => 1200]);

    $customer = PosCustomer::create(['vendor_id' => $ctx['vendor']->id, 'name' => 'Ada Obi', 'phone' => '08031234567']);
    PosDebtPayment::create([
        'pos_customer_id' => $customer->id,
        'vendor_id' => $ctx['vendor']->id,
        'collected_by' => $ctx['owner']->id,
        'pos_customer_ledger_entry_id' => PosCustomerLedgerEntry::create([
            'pos_customer_id' => $customer->id, 'vendor_id' => $ctx['vendor']->id,
            'direction' => 'payment', 'amount' => -3000, 'occurred_at' => '2026-10-05',
        ])->id,
        'method' => 'cash',
        'amount' => 3000,
        'collected_at' => '2026-10-05',
    ]);

    $from = CarbonImmutable::parse('2026-10-01', 'Africa/Lagos')->startOfDay()->utc();
    $to = CarbonImmutable::parse('2026-10-07', 'Africa/Lagos')->endOfDay()->utc();

    $days = $service->dailyPayments($ctx['vendor']->id, $from, $to);

    expect($days->pluck('date')->all())->toBe(['2026-10-03', '2026-10-04', '2026-10-05'])
        ->and($days[0]['sales'])->toBe(['cash' => 1075.0, 'card' => 0.0, 'bank_transfer' => 0.0, 'debt' => 0.0])
        ->and($days[1]['sales'])->toBe(['cash' => 1150.0, 'card' => 1075.0, 'bank_transfer' => 1000.0, 'debt' => 0.0])
        ->and($days[2]['sales'])->toBe(['cash' => 0.0, 'card' => 0.0, 'bank_transfer' => 0.0, 'debt' => 0.0])
        ->and($days[2]['repayments'])->toBe(3000.0);

    $total = $service->paymentBreakdown($ctx['vendor']->id, $from, $to);

    foreach (SalesReportService::SALE_TENDERS as $method) {
        expect(round($days->sum("sales.{$method}"), 2))->toBe($total['sales'][$method]);
    }
});

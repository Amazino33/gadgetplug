<?php

declare(strict_types=1);

namespace Database\Seeders\Demo;

use App\Actions\Inventory\AdjustStockAction;
use App\Actions\Pickings\RecordPickingPaymentAction;
use App\Actions\Pickings\ReleaseToPickerAction;
use App\Actions\Pos\RecordCustomerPaymentAction;
use App\Actions\Pos\RecordDebtRepaymentAction;
use App\Actions\Pos\RecordSaleReversalAction;
use App\Actions\Pos\ReverseCustomerDebtAction;
use App\Models\CashSubmission;
use App\Models\Category;
use App\Models\Picker;
use App\Models\PosCustomer;
use App\Models\PosCustomerLedgerEntry;
use App\Models\PosSale;
use App\Models\PosSaleItem;
use App\Models\PosSalePayment;
use App\Models\Product;
use App\Models\Store;
use App\Models\TillExpense;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * LOCAL DEMO ONLY. A November of trading at "Itel Home" under a demo
 * "Zeelink Tech (demo)" vendor, so the monthly statement draft can be looked at
 * with realistic data before production has any to show.
 *
 *   php artisan db:seed --class="Database\Seeders\Demo\ItelHomeNovemberDemoSeeder"
 *
 * Refuses to run on production, and refuses to run twice. Everything goes
 * through the same actions the app uses (stock movements, voids, repayments,
 * pickings), so the draft reads it exactly as it would read real trading.
 * Deterministic: the same data every run on a fresh database.
 */
class ItelHomeNovemberDemoSeeder extends Seeder
{
    public const VENDOR_NAME = 'Zeelink Tech (demo)';

    private const PHONES = [
        // name, price, cost
        ['Itel A70', 98000, 82000],
        ['Itel P55', 165000, 141000],
        ['Itel S24', 189000, 160000],
        ['Itel A05s', 72000, 60000],
        ['Itel Vision 5', 118000, 99000],
        ['Itel P40', 129000, 108000],
        ['Itel Zeno 10', 85000, 71000],
        ['Itel Power 70', 152000, 129000],
    ];

    public function run(): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('Demo data is never seeded on production.');
        }

        if (Vendor::where('name', self::VENDOR_NAME)->exists()) {
            $this->command?->warn('The demo vendor already exists; nothing seeded.');

            return;
        }

        // One transaction: a seed that fails halfway leaves nothing behind.
        \Illuminate\Support\Facades\DB::transaction(fn () => $this->seed());
    }

    private function seed(): void
    {
        mt_srand(2026);

        $owner = User::factory()->create(['name' => 'Zeelink Owner (demo)', 'email' => 'zeelink-owner-'.Str::random(6).'@demo.invalid']);
        $vendor = Vendor::create(['user_id' => $owner->id, 'name' => self::VENDOR_NAME]);
        $vendor->defaultStore->update(['name' => 'Zeelink Accesories']);

        $itel = Store::create(['vendor_id' => $vendor->id, 'name' => 'Itel Home', 'slug' => 'itel-home']);
        Store::create(['vendor_id' => $vendor->id, 'name' => 'Oraimo Store', 'slug' => 'oraimo-store']);
        Store::create(['vendor_id' => $vendor->id, 'name' => 'Zeelink Phones', 'slug' => 'zeelink-phones']);

        $cashier = User::factory()->create(['name' => 'Blessing (demo)', 'email' => 'blessing-'.Str::random(6).'@demo.invalid']);
        $cashier->stores()->attach($itel->id);
        $vendor->users()->syncWithoutDetaching([$cashier->id]);

        $category = Category::firstOrCreate(['name' => 'Phones (demo)']);
        $products = [];

        foreach (self::PHONES as [$name, $price, $cost]) {
            $products[] = Product::create([
                'vendor_id' => $vendor->id, 'store_id' => $itel->id, 'category_id' => $category->id,
                'name' => $name, 'price' => $price, 'cost_price' => $cost, 'stock_quantity' => 0, 'status' => 'published',
            ]);
        }

        // A product entered with stock and no movement record: the Data health
        // check should find it.
        Product::create([
            'vendor_id' => $vendor->id, 'store_id' => $itel->id, 'category_id' => $category->id,
            'name' => 'Itel Pad One (entered by hand)', 'price' => 110000, 'cost_price' => 93000, 'stock_quantity' => 3, 'status' => 'published',
        ]);

        $move = fn (Product $p, float $qty, string $type, \Carbon\CarbonInterface $at, array $o = []) => app(AdjustStockAction::class)->execute(
            productId: $p->id, quantityChanged: $qty, transactionType: $type, userId: $o['user'] ?? $owner->id,
            reference: $o['reference'] ?? null, description: $o['description'] ?? null,
            store: $itel, unitCost: $o['cost'] ?? null, allowNegative: true, occurredAt: $at,
        );

        // Opening stock: delivered in October.
        foreach ($products as $product) {
            $move($product, mt_rand(6, 12), 'restock', Carbon::parse('2026-10-15 09:00', 'UTC'), ['reference' => 'DEMO-PO-OCT', 'cost' => (float) $product->cost_price]);
        }

        // A November delivery of the fast sellers.
        foreach (array_slice($products, 0, 4) as $product) {
            $move($product, 8, 'restock', Carbon::parse('2026-11-10 09:00', 'UTC'), ['reference' => 'DEMO-PO-NOV', 'cost' => (float) $product->cost_price]);
        }

        $customers = collect(['Chinedu Eze', 'Aisha Bello', 'Femi Adeyemi'])->map(fn ($name, $i) => PosCustomer::create([
            'vendor_id' => $vendor->id, 'name' => $name.' (demo)', 'phone' => '0803000000'.$i,
        ]));

        // An old debt from August, partly the reason for the aging buckets.
        PosCustomerLedgerEntry::create([
            'pos_customer_id' => $customers[0]->id, 'vendor_id' => $vendor->id, 'direction' => 'charge',
            'amount' => 45000, 'store_id' => $itel->id, 'created_by' => $cashier->id,
            'occurred_at' => '2026-08-20', 'description' => 'Credit sale — August (demo)',
        ]);

        $sales = [];
        $day = Carbon::parse('2026-11-01', 'Africa/Lagos');

        while ($day->month === 11) {
            if (! $day->isSunday()) {
                $count = mt_rand(2, 6);

                for ($i = 0; $i < $count; $i++) {
                    $at = $day->copy()->setTime(mt_rand(9, 19), mt_rand(0, 59))->utc();
                    $product = $products[mt_rand(0, count($products) - 1)];
                    $roll = mt_rand(1, 100);
                    $method = match (true) {
                        $roll <= 50 => 'cash',
                        $roll <= 75 => 'bank_transfer',
                        $roll <= 88 => 'card',
                        $roll <= 95 => 'debt',
                        default => 'split',
                    };

                    // Every fifteenth sale reaches the server five hours late.
                    $late = count($sales) % 15 === 14 ? $at->copy()->addHours(5) : null;

                    $sales[] = $this->sale($vendor, $itel, $cashier, $product, $method, $at, $customers[mt_rand(0, 2)], $move, syncedAt: $late);
                }
            }

            $day->addDay();
        }

        // One sold below cost (a "manager's price").
        $this->sale($vendor, $itel, $cashier, $products[1], 'cash', Carbon::parse('2026-11-18 14:00', 'UTC'), null, $move, price: 130000);

        // Two voids, one of them a credit sale.
        $voider = app(RecordSaleReversalAction::class);
        foreach (collect($sales)->where('payment_method', 'cash')->take(1)->merge(collect($sales)->where('payment_method', 'debt')->take(1)) as $sale) {
            Carbon::setTestNow($sale->completed_at->copy()->addMinutes(mt_rand(5, 90)));
            foreach ($sale->items as $item) {
                $move($item->product, (float) $item->quantity, 'pos_void', now(), ['reference' => $sale->reference]);
            }
            $voider->void($sale, $owner, 'Rang the wrong phone (demo)');
            if ($sale->payment_method === 'debt') {
                app(ReverseCustomerDebtAction::class)->forVoid($sale);
            }
            Carbon::setTestNow();
        }

        // Debt repaid: once in cash at the till, once on the Customer Debts screen.
        Carbon::setTestNow('2026-11-21 11:00:00');
        app(RecordDebtRepaymentAction::class)->execute($customers[0], 20000, 'cash', $cashier, $itel->id, 'Part payment (demo)');
        app(RecordCustomerPaymentAction::class)->execute($customers[0], 10000, $owner, $itel->id, 'Paid the owner at the office (demo)');
        Carbon::setTestNow();

        // Till spending.
        foreach ([['2026-11-04 10:00', 8000, 'Diesel for the generator'], ['2026-11-12 13:00', 3500, 'Data for the POS terminal'], ['2026-11-26 09:30', 6000, 'Diesel for the generator']] as [$at, $amount, $reason]) {
            TillExpense::create(['vendor_id' => $vendor->id, 'store_id' => $itel->id, 'logged_by' => $cashier->id, 'amount' => $amount, 'reason' => $reason.' (demo)', 'spent_at' => Carbon::parse($at, 'UTC')]);
        }

        // Cash handed over most Saturdays, confirmed by the owner; one pending.
        foreach ([['2026-11-07 18:00', 'confirmed'], ['2026-11-14 18:00', 'confirmed'], ['2026-11-21 18:00', 'confirmed'], ['2026-11-28 18:00', 'pending']] as [$at, $status]) {
            CashSubmission::create([
                'vendor_id' => $vendor->id, 'store_id' => $itel->id, 'submitted_by' => $cashier->id, 'received_by' => $owner->id,
                'amount' => mt_rand(40, 70) * 10000, 'expected_amount' => 0, 'reason' => 'Weekly handover (demo)',
                'status' => $status, 'confirmed_at' => $status === 'confirmed' ? Carbon::parse($at, 'UTC') : null,
                'created_at' => Carbon::parse($at, 'UTC'), 'updated_at' => Carbon::parse($at, 'UTC'),
            ]);
        }

        // A hand adjustment and an old Inventory Count correction nobody approved.
        $move($products[5], -1, 'stock_adjustment', Carbon::parse('2026-11-16 12:00', 'UTC'), ['description' => 'Cracked screen, set aside (demo)']);
        $move($products[6], -2, 'audit_correction', Carbon::parse('2026-11-23 17:00', 'UTC'), ['reference' => 'Inventory Count #1', 'user' => $cashier->id, 'description' => 'Verified count. System had 7, found 5.']);

        // A trader takes two phones and pays part of one.
        $picker = Picker::create(['vendor_id' => $vendor->id, 'name' => 'Musa Bala (demo)']);
        Carbon::setTestNow('2026-11-19 10:00:00');
        $picking = app(ReleaseToPickerAction::class)->execute($picker, $itel, [['product_id' => $products[2]->id, 'quantity' => 2]]);
        app(RecordPickingPaymentAction::class)->execute($picker, $itel, 100000, [$picking->items->first()->id], userId: $cashier->id, paymentMethod: 'cash');
        Carbon::setTestNow();

        $this->command?->info("Seeded the demo vendor (#{$vendor->id}) with Itel Home as store #{$itel->id}.");
        $this->command?->line("  php artisan statement:draft {$itel->id} --month=2026-11");
    }

    private function sale(Vendor $vendor, Store $store, User $cashier, Product $product, string $method, Carbon $at, ?PosCustomer $customer, callable $move, ?float $price = null, ?Carbon $syncedAt = null): PosSale
    {
        $total = $price ?? (float) $product->price;
        $change = $method === 'cash' ? (float) (mt_rand(0, 3) * 1000) : 0.0;

        $sale = PosSale::create([
            'reference' => 'POS-'.strtoupper(Str::random(8)),
            'vendor_id' => $vendor->id, 'store_id' => $store->id, 'cashier_id' => $cashier->id,
            'customer_id' => $method === 'debt' ? $customer?->id : null,
            'subtotal' => $total, 'discount_amount' => 0, 'vat_amount' => 0, 'total' => $total,
            'payment_method' => $method,
            'amount_tendered' => match ($method) { 'cash' => $total + $change, 'split' => $total, default => 0 },
            'change_given' => $change, 'status' => 'completed',
            'synced' => true, 'synced_at' => $syncedAt ?? $at, 'completed_at' => $at,
        ]);

        PosSaleItem::create([
            'pos_sale_id' => $sale->id, 'product_id' => $product->id, 'product_name' => $product->name,
            'unit_price' => $total, 'unit_cost' => (float) $product->cost_price, 'quantity' => 1, 'total' => $total,
        ]);

        if ($method === 'split') {
            PosSalePayment::create(['pos_sale_id' => $sale->id, 'method' => 'cash', 'amount' => round($total * 0.4, 2)]);
            PosSalePayment::create(['pos_sale_id' => $sale->id, 'method' => 'bank_transfer', 'amount' => round($total * 0.6, 2)]);
        }

        if ($method === 'debt' && $customer) {
            PosSalePayment::create(['pos_sale_id' => $sale->id, 'method' => 'debt', 'amount' => $total]);
            PosCustomerLedgerEntry::create([
                'pos_customer_id' => $customer->id, 'vendor_id' => $vendor->id, 'direction' => 'charge', 'amount' => $total,
                'source_type' => $sale->getMorphClass(), 'source_id' => $sale->id, 'store_id' => $store->id,
                'created_by' => $cashier->id, 'occurred_at' => $at->copy()->setTimezone('Africa/Lagos')->toDateString(),
                'description' => "Credit sale {$sale->reference}",
            ]);
        }

        $move($product, -1, 'pos_sale', $at, ['reference' => $sale->reference, 'user' => $cashier->id]);

        return $sale->load('items.product');
    }
}

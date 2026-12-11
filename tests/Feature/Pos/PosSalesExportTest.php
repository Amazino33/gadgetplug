<?php

use App\Filament\Vendor\Pages\ReportsHub;
use App\Filament\Vendor\Resources\PosSales\Pages\ListPosSales;
use App\Jobs\ExportPosSalesJob;
use App\Models\Category;
use App\Models\Expense;
use App\Models\PosCustomer;
use App\Models\PosCustomerLedgerEntry;
use App\Models\PosDebtPayment;
use App\Models\PosReturn;
use App\Models\PosSale;
use App\Models\PosSaleItem;
use App\Models\PosSalePayment;
use App\Models\Product;
use App\Models\TillExpense;
use App\Models\User;
use App\Models\Vendor;
use App\Services\Export\PosSales\PosSalesExporter;
use App\Services\Export\PosSales\PosSalesExportFilters;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Livewire\Livewire;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;

require_once __DIR__.'/../Cash/Helpers.php';

uses(RefreshDatabase::class);

beforeEach(function () {
    // 10:00 in Lagos on 3 November.
    Carbon::setTestNow('2026-11-03 09:00:00');
});

afterEach(function () {
    Carbon::setTestNow();
});

function exportVendor(): array
{
    $vendor   = cashVendor();
    $owner    = User::find($vendor->user_id);
    $store    = $vendor->defaultStore;
    $category = Category::firstOrCreate(['name' => 'Export Category']);
    $product  = Product::create([
        'vendor_id'      => $vendor->id,
        'category_id'    => $category->id,
        'name'           => 'Malt 33cl',
        'price'          => 500,
        'stock_quantity' => 100,
        'status'         => 'published',
    ]);

    return compact('vendor', 'owner', 'store', 'product');
}

/** A sale on 2 Nov at the given UTC time, as the till writes one. */
function exportSale(array $ctx, array $over = []): PosSale
{
    return cashSale($ctx['vendor'], $ctx['store'], $ctx['owner']->id, array_merge([
        'completed_at' => '2026-11-02 10:00:00',
        'synced'       => true,
        'synced_at'    => $over['completed_at'] ?? '2026-11-02 10:00:00',
    ], $over));
}

function exportItem(PosSale $sale, Product $product, array $over = []): PosSaleItem
{
    return PosSaleItem::create(array_merge([
        'pos_sale_id'  => $sale->id,
        'product_id'   => $product->id,
        'product_name' => $product->name,
        'unit_price'   => 500,
        'quantity'     => 1,
        'total'        => 500,
    ], $over));
}

/** Run the export and read every sheet back as rows of plain values. */
function runExport(array $ctx, array $filters = []): array
{
    $path = sys_get_temp_dir().'/'.Str::uuid().'.xlsx';

    app(PosSalesExporter::class)->export(
        $ctx['vendor'],
        PosSalesExportFilters::fromArray(array_merge(['from' => '2026-11-02', 'to' => '2026-11-02'], $filters)),
        $ctx['owner'],
        $path,
    );

    $reader = new XlsxReader();
    $reader->open($path);
    $sheets = [];

    foreach ($reader->getSheetIterator() as $sheet) {
        foreach ($sheet->getRowIterator() as $row) {
            $sheets[$sheet->getName()][] = $row->toArray();
        }
    }

    $reader->close();
    @unlink($path);

    return $sheets;
}

/** Data rows of a sheet keyed by header. */
function sheetRows(array $sheets, string $name): array
{
    $rows    = $sheets[$name];
    $headers = array_shift($rows);

    return array_map(fn ($row) => array_combine($headers, array_pad($row, count($headers), null)), $rows);
}

/** A cell beside the first Summary row with this label: column 2 is the amount, 1 the count. */
function summaryValue(array $sheets, string $label, int $column = 2): mixed
{
    foreach ($sheets['Summary'] as $row) {
        if (($row[0] ?? null) === $label) {
            return $row[$column] ?? null;
        }
    }

    throw new RuntimeException("No summary row labelled {$label}.");
}

function actAsExportUser(Vendor $vendor, User $user): void
{
    test()->actingAs($user);
    Filament::setCurrentPanel(Filament::getPanel('vendor'));
    Filament::bootCurrentPanel();
    Filament::setTenant($vendor);
}

test('single-tender sales without payment lines export one payment row each', function () {
    $ctx = exportVendor();

    exportSale($ctx, ['reference' => 'POS-CASH', 'total' => 3000, 'amount_tendered' => 3000]);
    exportSale($ctx, ['reference' => 'POS-CARD', 'total' => 4000, 'payment_method' => 'card', 'amount_tendered' => 4000]);
    exportSale($ctx, [
        'reference'               => 'POS-XFER',
        'total'                   => 5000,
        'payment_method'          => 'bank_transfer',
        'amount_tendered'         => 5000,
        'bank_transfer_reference' => 'MNP-778',
    ]);

    expect(PosSalePayment::count())->toBe(0);

    $payments = collect(sheetRows(runExport($ctx), 'Payments'))->keyBy('Sale reference');

    expect($payments)->toHaveCount(3)
        ->and($payments['POS-CASH']['Method'])->toBe('Cash')
        ->and((float) $payments['POS-CASH']['Amount'])->toBe(3000.0)
        ->and($payments['POS-CARD']['Method'])->toBe('Card')
        ->and((float) $payments['POS-CARD']['Amount'])->toBe(4000.0)
        ->and($payments['POS-XFER']['Method'])->toBe('Transfer')
        ->and($payments['POS-XFER']['Reference (transfer / card)'])->toBe('MNP-778')
        ->and($payments['POS-XFER']['Recorded as'])->toBe('From the sale (single tender)')
        ->and($payments['POS-XFER']['Match key (amount|date|HH:MM)'])->toBe('5000.00|2026-11-02|11:00');
});

test('a split sale exports one row per part and the summary counts it once', function () {
    $ctx = exportVendor();

    // ₦8,000 owed; ₦5,000 cash and ₦4,000 card handed over, ₦1,000 change.
    $sale = exportSale($ctx, [
        'reference'       => 'POS-SPLIT',
        'total'           => 8000,
        'payment_method'  => 'split',
        'amount_tendered' => 9000,
        'change_given'    => 1000,
    ]);
    PosSalePayment::create(['pos_sale_id' => $sale->id, 'method' => 'cash', 'amount' => 5000]);
    PosSalePayment::create(['pos_sale_id' => $sale->id, 'method' => 'card', 'amount' => 4000, 'reference' => 'RRN-1']);

    $sheets   = runExport($ctx);
    $payments = sheetRows($sheets, 'Payments');

    expect($payments)->toHaveCount(2)
        ->and(collect($payments)->pluck('Method')->all())->toBe(['Cash', 'Card'])
        ->and((float) $payments[0]['Amount'])->toBe(4000.0)
        ->and((float) $payments[0]['Change given'])->toBe(1000.0)
        ->and((float) $payments[1]['Amount'])->toBe(4000.0)
        ->and(collect($payments)->sum(fn ($p) => (float) $p['Amount']))->toBe(8000.0);

    expect((float) summaryValue($sheets, 'Cash kept (received − change)'))->toBe(4000.0)
        ->and((float) summaryValue($sheets, 'Card'))->toBe(4000.0)
        ->and((float) summaryValue($sheets, 'Total taken (split sales counted by their parts)'))->toBe(8000.0);
});

test('a backfilled payment line replaces the sale columns instead of adding to them', function () {
    $ctx  = exportVendor();
    $sale = exportSale($ctx, ['total' => 8500, 'amount_tendered' => 10000, 'change_given' => 1500]);

    $before = $sale->paymentBreakdown();

    // What a backfill may write: either the amount owed or everything handed over.
    PosSalePayment::create(['pos_sale_id' => $sale->id, 'method' => 'cash', 'amount' => 8500]);
    $afterOwed = $sale->fresh()->paymentBreakdown();

    $sale->payments()->delete();
    PosSalePayment::create(['pos_sale_id' => $sale->id, 'method' => 'cash', 'amount' => 10000]);
    $afterTendered = $sale->fresh()->paymentBreakdown();

    expect($before)->toHaveCount(1)->and($before[0]->amount)->toBe(8500.0)->and($before[0]->fromSale)->toBeTrue()
        ->and($afterOwed)->toHaveCount(1)->and($afterOwed[0]->amount)->toBe(8500.0)->and($afterOwed[0]->fromSale)->toBeFalse()
        ->and($afterTendered)->toHaveCount(1)->and($afterTendered[0]->amount)->toBe(8500.0)->and($afterTendered[0]->change)->toBe(1500.0);
});

test('change given is taken off cash', function () {
    $ctx = exportVendor();

    exportSale($ctx, ['reference' => 'POS-CHANGE', 'total' => 8500, 'amount_tendered' => 10000, 'change_given' => 1500]);

    $sheets  = runExport($ctx);
    $payment = sheetRows($sheets, 'Payments')[0];

    expect((float) $payment['Amount'])->toBe(8500.0)
        ->and((float) $payment['Received'])->toBe(10000.0)
        ->and((float) $payment['Change given'])->toBe(1500.0)
        ->and((float) summaryValue($sheets, 'Cash received'))->toBe(10000.0)
        ->and((float) summaryValue($sheets, 'Change given'))->toBe(-1500.0)
        ->and((float) summaryValue($sheets, 'Cash kept (received − change)'))->toBe(8500.0);
});

test('voided sales are listed but left out of the totals', function () {
    $ctx = exportVendor();

    exportSale($ctx, ['reference' => 'POS-KEPT', 'total' => 2000, 'amount_tendered' => 2000]);
    exportSale($ctx, ['reference' => 'POS-VOID', 'total' => 7000, 'amount_tendered' => 7000, 'status' => 'voided']);

    $sheets   = runExport($ctx);
    $sales    = collect(sheetRows($sheets, 'Sales'))->keyBy('Reference');
    $payments = collect(sheetRows($sheets, 'Payments'))->keyBy('Sale reference');

    expect($sales['POS-VOID']['Status'])->toBe('VOIDED')
        ->and($payments['POS-VOID']['Voided'])->toBe('VOIDED')
        ->and($payments['POS-VOID']['Counts in totals'])->toBe('No')
        ->and($payments['POS-KEPT']['Voided'])->toBe('')
        ->and((float) summaryValue($sheets, 'Cash kept (received − change)'))->toBe(2000.0)
        ->and((float) summaryValue($sheets, 'Total taken (split sales counted by their parts)'))->toBe(2000.0)
        ->and(summaryValue($sheets, 'Voided (left out of every total)', 1))->toBe(1);
});

test('a sale at 00:30 in Lagos on 2 November is on 2 November', function () {
    $ctx = exportVendor();

    // 23:30 UTC on 1 Nov is 00:30 on 2 Nov in Lagos.
    exportSale($ctx, ['reference' => 'POS-MIDNIGHT', 'completed_at' => '2026-11-01 23:30:00']);

    $second = sheetRows(runExport($ctx, ['from' => '2026-11-02', 'to' => '2026-11-02']), 'Sales');
    $first  = runExport($ctx, ['from' => '2026-11-01', 'to' => '2026-11-01']);

    expect($second)->toHaveCount(1)
        ->and($second[0]['Date (Lagos)'])->toBe('2026-11-02')
        ->and($second[0]['Time (Lagos)'])->toBe('00:30:00')
        ->and($second[0]['Completed at (UTC)'])->toBe('2026-11-01 23:30:00')
        ->and(array_slice($first['Sales'], 1))->toBe([]);
});

test('an export never carries another vendor\'s sales, even given its branch', function () {
    $mine   = exportVendor();
    $theirs = exportVendor();

    exportSale($mine, ['reference' => 'POS-MINE']);
    exportSale($theirs, ['reference' => 'POS-THEIRS']);

    $all     = runExport($mine);
    $guessed = runExport($mine, ['store_id' => $theirs['store']->id]);

    expect(collect(sheetRows($all, 'Sales'))->pluck('Reference')->all())->toBe(['POS-MINE'])
        ->and(array_slice($guessed['Sales'], 1))->toBe([]);
});

test('the export button needs export_sales; the owner always has it', function () {
    $ctx = exportVendor();
    cashRoles($ctx['vendor']);

    $clerk = User::factory()->create();
    $ctx['vendor']->users()->syncWithoutDetaching([$clerk->id]);
    $clerk->givePermissionTo('view_inventory_reports', 'view_reports_hub');

    $manager = User::factory()->create();
    $ctx['vendor']->users()->syncWithoutDetaching([$manager->id]);
    setPermissionsTeamId($ctx['vendor']->id);
    $manager->assignRole('store_admin');
    $manager->givePermissionTo('view_reports_hub');

    actAsExportUser($ctx['vendor'], $ctx['owner']);
    Livewire::test(ListPosSales::class)->assertActionVisible('exportSales');

    actAsExportUser($ctx['vendor'], $clerk);
    Livewire::test(ListPosSales::class)->assertActionHidden('exportSales');
    Livewire::test(ReportsHub::class)->assertActionHidden('exportSales');

    actAsExportUser($ctx['vendor'], $manager);
    Livewire::test(ListPosSales::class)->assertActionVisible('exportSales');
    Livewire::test(ReportsHub::class)->assertActionVisible('exportSales');
});

test('the owner downloads a small export straight away', function () {
    $ctx = exportVendor();
    exportSale($ctx);

    actAsExportUser($ctx['vendor'], $ctx['owner']);

    Livewire::test(ListPosSales::class)
        ->callAction('exportSales', ['from' => '2026-11-02', 'to' => '2026-11-02', 'format' => 'xlsx'])
        ->assertFileDownloaded($ctx['vendor']->slug.'_pos-sales_2026-11-02_2026-11-02.xlsx');
});

test('a range over 31 days is queued and its link only works for whoever asked', function () {
    // Only the export: Filament queues its database notifications too.
    Queue::fake([ExportPosSalesJob::class]);

    $ctx = exportVendor();
    exportSale($ctx);

    actAsExportUser($ctx['vendor'], $ctx['owner']);

    Livewire::test(ListPosSales::class)
        ->callAction('exportSales', ['from' => '2026-09-01', 'to' => '2026-11-02', 'format' => 'xlsx'])
        ->assertNoFileDownloaded();

    Queue::assertPushed(ExportPosSalesJob::class, fn ($job) => $job->filters['from'] === '2026-09-01');

    // Run it for real and follow the link in the notification.
    $job = new ExportPosSalesJob($ctx['vendor']->id, $ctx['owner']->id, ['from' => '2026-09-01', 'to' => '2026-11-02']);
    $job->handle(app(PosSalesExporter::class));

    $notification = $ctx['owner']->notifications()->latest()->first();
    $url          = $notification->data['actions'][0]['url'];

    $this->actingAs($ctx['owner'])->get($url)->assertOk()->assertDownload($ctx['vendor']->slug.'_pos-sales_2026-09-01_2026-11-02.xlsx');
    // Refused, which this app answers with a redirect rather than a bare 403.
    $this->actingAs(User::factory()->create())->get($url)->assertRedirect();

    Carbon::setTestNow(now()->addHours(25));
    $this->actingAs($ctx['owner'])->get($url)->assertRedirect();
});

test('half-quantity items export as halves', function () {
    $ctx  = exportVendor();
    $sale = exportSale($ctx, ['total' => 14550, 'amount_tendered' => 14550]);

    exportItem($sale, $ctx['product'], [
        'unit_name'       => 'Crate',
        'unit_qty'        => 1.5,
        'quantity'        => 36,
        'unit_price'      => 404.17,
        'sold_unit_price' => 9700,
        'half_unit_price' => 4850,
        'total'           => 14550,
    ]);

    $sheets = runExport($ctx);
    $item   = sheetRows($sheets, 'Items')[0];

    expect((float) $item['Quantity'])->toBe(1.5)
        ->and((float) $item['Base units'])->toBe(36.0)
        ->and($item['Unit'])->toBe('Crate')
        ->and((float) $item['Sold unit price'])->toBe(9700.0)
        ->and((float) sheetRows($sheets, 'Sales')[0]['Items'])->toBe(1.5);
});

test('a price other than today\'s is flagged on the item', function () {
    $ctx  = exportVendor();
    $sale = exportSale($ctx, ['total' => 900, 'amount_tendered' => 900]);

    exportItem($sale, $ctx['product'], ['product_name' => 'At list', 'unit_price' => 500, 'total' => 500]);
    exportItem($sale, $ctx['product'], ['product_name' => 'Cut', 'unit_price' => 400, 'total' => 400]);

    $items = collect(sheetRows(runExport($ctx), 'Items'))->keyBy('Product');

    expect($items['At list']['Differs from current price'])->toBe('No')
        ->and($items['Cut']['Differs from current price'])->toBe('Yes');
});

test('expected cash is cash kept plus cash repayments less cash refunds and till expenses', function () {
    $ctx = exportVendor();

    $sale = exportSale($ctx, ['reference' => 'POS-E', 'total' => 10000, 'amount_tendered' => 10000]);

    PosReturn::create([
        'reference'        => 'RET-1',
        'vendor_id'        => $ctx['vendor']->id,
        'original_sale_id' => $sale->id,
        'cashier_id'       => $ctx['owner']->id,
        'return_items'     => [['product_name' => 'Malt 33cl', 'quantity' => 2, 'unit_price' => 500, 'total' => 1000]],
        'refund_amount'    => 1000,
        'refund_method'    => 'cash',
        'reason'           => 'Wrong flavour',
        'created_at'       => '2026-11-02 12:00:00',
    ]);

    $customer = PosCustomer::create(['vendor_id' => $ctx['vendor']->id, 'name' => 'Chidi', 'phone' => '08030000000']);
    $entry    = PosCustomerLedgerEntry::create([
        'pos_customer_id' => $customer->id,
        'vendor_id'       => $ctx['vendor']->id,
        'direction'       => PosCustomerLedgerEntry::DIRECTION_PAYMENT,
        'amount'          => -2000,
        'occurred_at'     => '2026-11-02',
    ]);
    PosDebtPayment::create([
        'pos_customer_id'              => $customer->id,
        'vendor_id'                    => $ctx['vendor']->id,
        'store_id'                     => $ctx['store']->id,
        'collected_by'                 => $ctx['owner']->id,
        'pos_customer_ledger_entry_id' => $entry->id,
        'method'                       => 'cash',
        'amount'                       => 2000,
        'collected_at'                 => '2026-11-02',
    ]);

    Expense::create([
        'vendor_id'   => $ctx['vendor']->id,
        'store_id'    => $ctx['store']->id,
        'category'    => 'other',
        'amount'      => 300,
        'description' => 'Fuel for generator',
        'incurred_at' => '2026-11-02',
        'posted_at'   => '2026-11-02 13:00:00',
        'created_by'  => $ctx['owner']->id,
    ]);
    TillExpense::create([
        'vendor_id' => $ctx['vendor']->id,
        'store_id'  => $ctx['store']->id,
        'logged_by' => $ctx['owner']->id,
        'amount'    => 200,
        'reason'    => 'Pure water',
        'spent_at'  => '2026-11-02 14:00:00',
    ]);

    $sheets = runExport($ctx);

    expect((float) summaryValue($sheets, 'Expected cash = cash kept + cash debt repayments − cash refunds − cash expenses'))
        ->toBe(10500.0)
        ->and(sheetRows($sheets, 'Voids & Refunds')[0]['Items returned'])->toBe('2 × Malt 33cl')
        ->and(collect(sheetRows($sheets, 'Debt'))->pluck('Kind')->all())->toBe(['Repayment'])
        ->and(collect(sheetRows($sheets, 'Cash Out'))->pluck('Type')->all())->toBe(['Expense (paid from till)', 'Till expense']);
});

test('the CSV format zips one file per sheet', function () {
    $ctx = exportVendor();
    exportSale($ctx, ['total' => 1234.5, 'amount_tendered' => 1234.5]);

    $path = sys_get_temp_dir().'/'.Str::uuid().'.zip';
    app(PosSalesExporter::class)->export(
        $ctx['vendor'],
        PosSalesExportFilters::fromArray(['from' => '2026-11-02', 'to' => '2026-11-02', 'format' => 'csv']),
        $ctx['owner'],
        $path,
    );

    $zip = new ZipArchive();
    $zip->open($path);
    $names = collect(range(0, $zip->numFiles - 1))->map(fn ($i) => $zip->getNameIndex($i))->all();
    $sales = $zip->getFromName($ctx['vendor']->slug.'_pos-sales_2026-11-02_2026-11-02_sales.csv');
    $zip->close();
    @unlink($path);

    expect($names)->toHaveCount(7)
        ->and($sales)->toContain('1234.50');
});

test('staff kept to one branch only export that branch', function () {
    $ctx    = exportVendor();
    $second = App\Models\Store::create(['vendor_id' => $ctx['vendor']->id, 'name' => 'Second Branch']);

    exportSale($ctx, ['reference' => 'POS-HERE']);
    cashSale($ctx['vendor'], $second, $ctx['owner']->id, ['reference' => 'POS-THERE', 'completed_at' => '2026-11-02 10:00:00']);

    $staff = User::factory()->create();
    $ctx['vendor']->users()->syncWithoutDetaching([$staff->id]);
    $staff->stores()->attach($ctx['store']->id);

    $filters = App\Filament\Vendor\Actions\ExportPosSalesAction::filtersFor(
        $ctx['vendor'],
        $staff,
        ['from' => '2026-11-02', 'to' => '2026-11-02'],
    );
    $guessed = App\Filament\Vendor\Actions\ExportPosSalesAction::filtersFor(
        $ctx['vendor'],
        $staff,
        ['from' => '2026-11-02', 'to' => '2026-11-02', 'store_id' => $second->id],
    );

    $exporter = app(PosSalesExporter::class);

    expect($exporter->salesQuery($ctx['vendor']->id, $filters)->pluck('reference')->all())->toBe(['POS-HERE'])
        ->and($exporter->salesQuery($ctx['vendor']->id, $guessed)->count())->toBe(0)
        ->and($filters->includeCosts)->toBeFalse();
});

test('the migration grants export_sales to the default manager roles only', function () {
    $ctx = exportVendor();
    cashRoles($ctx['vendor']);

    $permission = Spatie\Permission\Models\Permission::findByName('export_sales', 'web');
    $admin      = Spatie\Permission\Models\Role::where('team_id', $ctx['vendor']->id)->where('name', 'store_admin')->first();
    $keeper     = Spatie\Permission\Models\Role::where('team_id', $ctx['vendor']->id)->where('name', 'storekeeper')->first();
    $custom     = Spatie\Permission\Models\Role::create(['name' => 'night_shift', 'guard_name' => 'web', 'team_id' => $ctx['vendor']->id]);

    // As a vendor's roles stood before this shipped.
    $admin->revokePermissionTo($permission);

    (require database_path('migrations/2026_11_03_090000_add_export_sales_permission.php'))->up();

    expect($admin->fresh()->hasPermissionTo('export_sales'))->toBeTrue()
        ->and($keeper->fresh()->hasPermissionTo('export_sales'))->toBeFalse()
        ->and($custom->fresh()->hasPermissionTo('export_sales'))->toBeFalse();
});

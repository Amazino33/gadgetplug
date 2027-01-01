<?php

use App\Filament\Vendor\Resources\ActivityLog\Pages\ListActivities;
use App\Filament\Vendor\Resources\Products\Pages\ListProducts;
use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorActivity;
use App\Services\VendorRoles;
use App\Support\ProductExportLog;
use Database\Seeders\VendorPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

// "Who took a copy of my products and prices, and when?"

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->vendor = Vendor::create(['user_id' => $this->owner->id, 'name' => 'Export Shop']);
    $this->vendor->forceFill(['plan' => Vendor::PLAN_PAID])->save();
    (new VendorPermissionsSeeder)->run();
    VendorRoles::seedFor($this->vendor);

    $this->category = Category::create(['name' => 'Groceries']);
    $this->products = collect(['Milo', 'Peak', 'Omo'])->map(fn ($name) => Product::create([
        'vendor_id' => $this->vendor->id, 'category_id' => $this->category->id, 'name' => $name, 'price' => 100, 'status' => $name === 'Omo' ? 'draft' : 'published',
    ]));

    // Another shop's, made before the panel opens: it stamps its own shop on new records.
    $this->notOurs = Product::create([
        'vendor_id' => Vendor::create(['user_id' => User::factory()->create()->id, 'name' => 'Other'])->id,
        'category_id' => $this->category->id, 'name' => 'Not ours', 'price' => 100, 'status' => 'published',
    ]);

    $this->actingAs($this->owner);
    Filament::setCurrentPanel(Filament::getPanel('vendor'));
    Filament::bootCurrentPanel();
    Filament::setTenant($this->vendor);
});

function exportRows()
{
    return VendorActivity::where('log_name', ProductExportLog::LOG_NAME)->get();
}

test('Export writes who, how many, the file type and where from', function () {
    Livewire::test(ListProducts::class)
        ->callAction('export', ['format' => 'xlsx', 'status' => 'published'])
        ->assertFileDownloaded();

    $row = exportRows()->sole();

    expect($row->causer_id)->toBe($this->owner->id)
        ->and($row->vendor_id)->toBe($this->vendor->id)
        ->and($row->description)->toBe('Exported 2 products')
        ->and($row->properties['products'])->toBe(2)
        ->and($row->properties['file'])->toBe('Excel')
        ->and($row->properties['status'])->toBe('published')
        ->and($row->properties['ip'])->not->toBeEmpty();
});

test('exporting ticked products counts only this shop\'s own', function () {
    Livewire::test(ListProducts::class)->call('exportSelected', [$this->products[0]->id, $this->notOurs->id], 'csv');

    expect(exportRows()->sole()->properties['products'])->toBe(1)
        ->and(exportRows()->sole()->description)->toBe('Exported 1 product')
        ->and(exportRows()->sole()->properties['chosen'])->toBe('ticked on the list');
});

test('someone without the permission exports nothing and leaves no record', function () {
    $staff = User::factory()->create();
    $this->vendor->users()->attach($staff->id);
    $this->actingAs($staff);

    $page = new ListProducts;
    expect($page->exportSelected([$this->products[0]->id]))->toBeNull()
        ->and(exportRows())->toHaveCount(0);
});

test('a logging fault never stops the download', function () {
    VendorActivity::creating(fn () => throw new RuntimeException('log is down'));

    Livewire::test(ListProducts::class)
        ->callAction('export', ['format' => 'csv'])
        ->assertFileDownloaded();
});

test('the Activity Log can show product exports only', function () {
    ProductExportLog::record($this->vendor, $this->owner, 3, 'csv');
    $export = exportRows()->sole();
    $other = activity()->causedBy($this->owner)->performedOn($this->vendor)->log('Something else');

    Livewire::test(ListActivities::class)
        ->filterTable('product_exports')
        ->assertCanSeeTableRecords([$export])
        ->assertCanNotSeeTableRecords([$other]);
});

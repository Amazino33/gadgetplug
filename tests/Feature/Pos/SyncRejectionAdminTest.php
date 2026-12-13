<?php

// Phase 1 of the monthly store statement: platform staff see every business's
// refused offline sales; nobody else reaches the admin list.

use App\Filament\Resources\PosSyncRejections\PosSyncRejectionResource;
use App\Models\PosSyncRejection;
use App\Models\User;
use App\Models\Vendor;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

function p1AdminUser(): User
{
    Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);
    $admin = User::factory()->create();
    $admin->assignRole('super_admin');

    return $admin;
}

it('shows the admin list to platform staff and refuses everyone else', function () {
    $vendor = Vendor::create(['user_id' => User::factory()->create()->id, 'name' => 'Some Shop']);
    PosSyncRejection::create([
        'vendor_id' => $vendor->id, 'offline_id' => 'x1', 'status' => 'rejected',
        'reason' => 'This sale carries a malformed receipt token.',
        'payload' => [], 'first_seen_at' => now(), 'last_seen_at' => now(),
    ]);

    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $url = PosSyncRejectionResource::getUrl('index');

    $this->actingAs(p1AdminUser())->get($url)
        ->assertOk()
        ->assertSee('Some Shop')
        ->assertSee('malformed receipt token');

    $vendorOwner = User::find($vendor->user_id);
    expect($this->actingAs($vendorOwner)->get($url)->isOk())->toBeFalse();
});

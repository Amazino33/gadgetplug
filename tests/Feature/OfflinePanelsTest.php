<?php

use App\Models\User;
use App\Models\Vendor;
use App\Services\VendorRoles;
use Database\Seeders\VendorPermissionsSeeder;

// Every panel switches on the site's offline helper (public/sw.js), so its
// pages open from the saved copy with no network, as the storefront's did.

test('every panel switches on the offline helper', function (string $path) {
    $this->get($path)->assertOk()->assertSee("navigator.serviceWorker.register('/sw.js'", false);
})->with(['/admin/login', '/staff/login']);

test('the shop panel (/plug) switches it on too', function () {
    (new VendorPermissionsSeeder())->run();
    $owner = User::factory()->create();
    $vendor = Vendor::create(['user_id' => $owner->id, 'name' => 'Offline Shop '.uniqid()]);
    VendorRoles::seedFor($vendor);

    $this->actingAs($owner)->get("/plug/{$vendor->slug}/dashboard")->assertOk()
        ->assertSee("navigator.serviceWorker.register('/sw.js'", false);
});

test('the offline helper no longer leaves the admin and shop panels out', function () {
    $sw = file_get_contents(public_path('sw.js'));

    expect($sw)->not->toContain("url.pathname.startsWith('/admin/')")
        ->not->toContain("url.pathname.startsWith('/plug/')")
        ->toContain("You\\'re offline: this is the copy saved")
        ->toContain("const CACHE_VERSION = 'v3'");
});

// ── Keeping open pages up to date after a deploy ─────────────────────────

test('/app-version says which deploy is live, and changes when one goes out', function () {
    $first = $this->getJson('/app-version')->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json('v');
    expect($first)->toBe(\App\Support\AppVersion::current())->toHaveLength(12);

    // A deploy rewrites the front-end files.
    $manifest = public_path('build/manifest.json');
    $before = filemtime($manifest);
    touch($manifest, $before + 60);
    clearstatcache();

    try {
        expect($this->getJson('/app-version')->json('v'))->not->toBe($first);
    } finally {
        touch($manifest, $before);
        clearstatcache();
    }
});

test('panels watch for a new deploy and refresh themselves at a safe moment', function () {
    $this->get('/admin/login')->assertOk()
        ->assertSee("fetch('/app-version'", false)
        ->assertSee(\App\Support\AppVersion::current(), false)
        ->assertSee('livewire:navigate', false);
});

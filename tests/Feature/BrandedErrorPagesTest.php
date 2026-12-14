<?php

use Illuminate\Support\Facades\Route;

beforeEach(function () {
    Route::get('/_test/abort/{code}', fn (int $code) => abort($code));
});

it('shows the branded 404 page', function () {
    $this->get('/_test/abort/404')
        ->assertNotFound()
        ->assertSee("This page isn't plugged in")
        ->assertSee('Go to homepage');
});

it('shows the branded 500 page', function () {
    $this->get('/_test/abort/500')
        ->assertStatus(500)
        ->assertSee('Something short-circuited')
        ->assertSee('Try again');
});

it('shows the branded 503 page with the auto-retry countdown', function () {
    $this->get('/_test/abort/503')
        ->assertStatus(503)
        ->assertSee("We're plugging back in")
        ->assertSee('retry-bar')
        ->assertSee('location.replace(location.href)', false);
});

it('links to WhatsApp on the 503 page only when a support number is set', function () {
    config(['app.support_whatsapp' => null]);
    $this->get('/_test/abort/503')->assertDontSee('wa.me');

    config(['app.support_whatsapp' => '+234 801 234 5678']);
    $this->get('/_test/abort/503')->assertSee('https://wa.me/2348012345678', false);
});

it('ships a static 503 page that the web server can serve without PHP', function () {
    $html = file_get_contents(public_path('503.html'));

    expect($html)
        ->toContain("We're plugging back in")
        ->not->toContain('{{')
        ->not->toContain('<?php');

    expect(file_get_contents(public_path('.htaccess')))
        ->toContain('ErrorDocument 503 /503.html');
});

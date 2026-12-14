<?php

use Illuminate\Support\Facades\Route;

/**
 * These two endpoints did nothing: mass-update only fired events nobody listens to, and
 * directory/copy was an empty stub that reported success. Neither was reachable from the UI.
 */
it('no longer registers the stray mass-update and directory copy routes', function (string $name) {
    expect(Route::has($name))->toBeFalse();
})->with(['admin.dam.assets.mass_update', 'admin.dam.directory.copy']);

it('returns 404 for the removed endpoints', function (string $uri) {
    $this->loginAsAdmin();

    $this->postJson('/'.config('app.admin_url').'/dam/'.$uri, ['indices' => [1], 'value' => 1])
        ->assertNotFound();
})->with(['assets/mass-update', 'directory/copy']);

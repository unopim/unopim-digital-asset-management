<?php

use Illuminate\Support\Facades\Storage;
use Webkul\DAM\Models\Directory;

beforeEach(function () {
    $this->loginAsAdmin();
    Storage::fake(Directory::getAssetDisk());
});

it('returns 400 (not 500) for a path that climbs out of the disk', function (string $route, string $path) {
    $url = $route === 'admin.dam.file.fetch'
        ? '/'.config('app.admin_url').'/dam/file/fetch/'.$path
        : route($route, ['path' => $path]);

    $this->getJson($url)
        ->assertStatus(400)
        ->assertJson(['error' => trans('dam::app.admin.dam.file.not-found')]);
})->with([
    'fetch'                 => ['admin.dam.file.fetch', 'assets/../../../../etc/passwd'],
    'thumbnail'             => ['admin.dam.file.thumbnail', '../../../../etc/passwd'],
    'preview'               => ['admin.dam.file.preview', '../../../../etc/passwd'],
    'thumbnail url-encoded' => ['admin.dam.file.thumbnail', '..%2F..%2F..%2Fetc%2Fpasswd'],
    'preview backslash'     => ['admin.dam.file.preview', 'assets\\..\\..\\..\\etc\\passwd'],
]);

it('returns 400 (not 500) when path is an array', function (string $route) {
    $this->getJson(route($route).'?path[]=assets/x.png')
        ->assertStatus(400)
        ->assertJson(['error' => trans('dam::app.admin.dam.file.not-found')]);
})->with(['admin.dam.file.thumbnail', 'admin.dam.file.preview']);

it('returns 400 (not 500 or a deprecation) when path is missing', function (string $route) {
    $this->getJson(route($route))
        ->assertStatus(400)
        ->assertJson(['error' => trans('dam::app.admin.dam.file.not-found')]);
})->with(['admin.dam.file.thumbnail', 'admin.dam.file.preview']);

it('still serves a file whose name contains two dots', function (string $route) {
    $path = 'assets/Root/report..final.pdf';
    Storage::disk(Directory::getAssetDisk())->put($path, "%PDF-1.4\n%%EOF");

    $url = $route === 'admin.dam.file.fetch'
        ? '/'.config('app.admin_url').'/dam/file/fetch/'.$path
        : route($route, ['path' => $path]);

    // Non-image thumbnails redirect, the rest serve: either way not refused.
    expect($this->get($url)->getStatusCode())->toBeIn([200, 302]);
})->with(['admin.dam.file.fetch', 'admin.dam.file.thumbnail', 'admin.dam.file.preview']);

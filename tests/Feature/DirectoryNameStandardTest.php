<?php

use Illuminate\Support\Facades\Storage;
use Webkul\DAM\Models\Directory;

beforeEach(function () {
    $this->loginAsAdmin();
    $this->disk = Directory::getAssetDisk();
    Storage::fake($this->disk);
    Storage::disk($this->disk)->makeDirectory('assets/Root');
});

it('accepts standard directory names, including non-English letters', function (string $name) {
    $this->postJson(route('admin.dam.directory.store'), ['name' => $name, 'parent_id' => 1])
        ->assertOk();

    expect(Directory::where('name', $name)->exists())->toBeTrue();
})->with([
    'Product Images',
    'summer_2026-v2',
    'Specs (old) & drafts',
    'v1..2',
    'Café Größe',
    '製品画像',
    'CONFIG',
    'con-tracts',
]);

it('rejects names with characters outside the allowed set', function (string $name) {
    $this->postJson(route('admin.dam.directory.store'), ['name' => $name, 'parent_id' => 1])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['name' => trans('dam::app.admin.dam.index.directory.name-invalid-characters')]);
})->with([
    'percent'   => ['100%'],
    'encoded'   => ['a%2Fb'],
    'emoji'     => ['photos 📷'],
    'tab'       => ["tab\tname"],
    'newline'   => ["line\nbreak"],
    'null byte' => ["nul\0byte"],
    'hash'      => ['#tag'],
    'slash'     => ['a/b'],
]);

it('rejects names with a bad start, end or double space', function (string $name) {
    $this->postJson(route('admin.dam.directory.store'), ['name' => $name, 'parent_id' => 1])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['name' => trans('dam::app.admin.dam.index.directory.name-invalid-format')]);
})->with([
    'leading dot'    => ['.hidden'],
    'trailing dot'   => ['a.'],
    'double space'   => ['two  spaces'],
    'leading dash'   => ['-draft'],
]);

it('rejects names made only of dots', function (string $name) {
    $this->postJson(route('admin.dam.directory.store'), ['name' => $name, 'parent_id' => 1])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['name' => trans('dam::app.admin.dam.index.directory.name-reserved')]);
})->with(['.', '..', '...']);

it('rejects Windows reserved device names in any case, with or without an extension', function (string $name) {
    $this->postJson(route('admin.dam.directory.store'), ['name' => $name, 'parent_id' => 1])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['name' => trans('dam::app.admin.dam.index.directory.name-system-reserved')]);
})->with(['CON', 'nul', 'Aux', 'PRN.txt', 'com1', 'LPT9.tar.gz']);

it('trims surrounding spaces before saving', function () {
    $this->postJson(route('admin.dam.directory.store'), ['name' => '  Trimmed  ', 'parent_id' => 1])
        ->assertOk();

    expect(Directory::where('name', 'Trimmed')->exists())->toBeTrue();
});

it('limits the name to 255 bytes, not characters', function () {
    $this->postJson(route('admin.dam.directory.store'), ['name' => str_repeat('a', 255), 'parent_id' => 1])
        ->assertOk();

    // 128 three-byte characters = 384 bytes, well under 255 characters.
    $this->postJson(route('admin.dam.directory.store'), ['name' => str_repeat('製', 128), 'parent_id' => 1])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['name' => trans('dam::app.admin.dam.index.directory.name-too-long', ['max' => 255])]);
});

it('treats names that differ only by case as duplicates in the same parent', function () {
    Directory::factory()->create(['name' => 'Photos', 'parent_id' => 1]);

    $this->postJson(route('admin.dam.directory.store'), ['name' => 'PHOTOS', 'parent_id' => 1])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['name' => trans('dam::app.admin.dam.index.directory.name-unique')]);
});

it('checks rename uniqueness against the folder\'s own parent', function () {
    $parent = Directory::factory()->create(['name' => 'Parent', 'parent_id' => 1]);
    Directory::factory()->create(['name' => 'Taken', 'parent_id' => $parent->id]);
    Directory::factory()->create(['name' => 'Elsewhere', 'parent_id' => 1]);
    $child = Directory::factory()->create(['name' => 'Child', 'parent_id' => $parent->id]);

    $this->postJson(route('admin.dam.directory.update'), ['id' => $child->id, 'name' => 'taken'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['name' => trans('dam::app.admin.dam.index.directory.name-unique')]);

    Storage::disk($this->disk)->makeDirectory('assets/Root/Parent/Child');

    $this->postJson(route('admin.dam.directory.update'), ['id' => $child->id, 'name' => 'Elsewhere'])
        ->assertOk();

    expect($child->fresh()->name)->toBe('Elsewhere');
});

it('lets a folder be renamed to a different case of its own name', function () {
    $directory = Directory::factory()->create(['name' => 'photos', 'parent_id' => 1]);
    Storage::disk($this->disk)->makeDirectory('assets/Root/photos');

    $this->postJson(route('admin.dam.directory.update'), ['id' => $directory->id, 'name' => 'Photos'])
        ->assertOk();

    expect($directory->fresh()->name)->toBe('Photos');
});

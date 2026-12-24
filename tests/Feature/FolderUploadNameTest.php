<?php

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Webkul\DAM\Models\Directory;

beforeEach(function () {
    $this->loginAsAdmin();
    $this->disk = Directory::getAssetDisk();
    Storage::fake($this->disk);

    $this->root = Directory::factory()->create(['name' => 'FolderUploadRoot', 'parent_id' => null]);
    Storage::disk($this->disk)->makeDirectory('assets/'.$this->root->name);
});

it('reuses an existing folder whose name differs only by letter case', function () {
    $existing = Directory::factory()->create(['name' => 'Photos', 'parent_id' => $this->root->id]);
    Storage::disk($this->disk)->makeDirectory('assets/'.$this->root->name.'/Photos');

    $this->postJson(route('admin.dam.assets.upload_folder'), [
        'files'          => [UploadedFile::fake()->image('a.png', 4, 4), UploadedFile::fake()->image('b.png', 4, 4)],
        'relative_paths' => ['photos/a.png', 'PHOTOS/b.png'],
        'directory_id'   => $this->root->id,
        'preserve_root'  => '1',
    ])->assertCreated();

    expect(Directory::where('parent_id', $this->root->id)->pluck('id')->all())->toBe([$existing->id]);
});

it('skips files in a folder whose name the folder name rule refuses', function () {
    $this->postJson(route('admin.dam.assets.upload_folder'), [
        'files'          => [UploadedFile::fake()->image('a.png', 4, 4), UploadedFile::fake()->image('b.png', 4, 4)],
        'relative_paths' => ['bad#name/a.png', 'Good name/b.png'],
        'directory_id'   => $this->root->id,
        'preserve_root'  => '1',
    ])->assertCreated();

    expect(Directory::where('parent_id', $this->root->id)->pluck('name')->all())->toBe(['Good name']);
});

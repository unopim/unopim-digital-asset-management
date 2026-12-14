<?php

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Webkul\DAM\Integrations\SmartImport\AssetMediaStore;
use Webkul\DAM\Jobs\ProcessAssetUpload;
use Webkul\DAM\Models\Asset;
use Webkul\DAM\Models\Directory;
use Webkul\SmartImport\Contracts\MediaStore;
use Webkul\SmartImport\Models\SmartImportRun;
use Webkul\User\Models\Admin;
use Webkul\User\Models\Role;

uses(DatabaseTransactions::class);

beforeEach(function () {
    if (! interface_exists(MediaStore::class)) {
        $this->markTestSkipped('Needs the smart import of UnoPim 3.2.');
    }

    Storage::fake('public');
    Storage::fake(Directory::getAssetDisk());
    Queue::fake();

    config(['dam.smart_import.directory' => 'Smart Import '.uniqid()]);

    $root = Directory::query()->whereNull('parent_id')->orderBy('id')->first()
        ?? Directory::factory()->create(['name' => 'Root', 'parent_id' => null]);

    Storage::disk(Directory::getAssetDisk())->makeDirectory(Directory::ASSETS_DIRECTORY.'/'.$root->generatePath());

    $this->actingAs(Admin::factory()->create(['role_id' => Role::factory()->create(['permission_type' => 'all'])->id]), 'admin');

    $this->run = SmartImportRun::query()->create(['file_name' => 'feed.csv', 'admin_id' => auth('admin')->id()]);
});

it('registers the asset library as a smart import media store', function () {
    expect(config('smart_import.media_stores'))->toContain(AssetMediaStore::class)
        ->and(app(AssetMediaStore::class)->type())->toBe('asset');
});

it('keeps an imported file in the smart import folder of the asset library', function () {
    Storage::disk('public')->put('smart-import/1/media/red.jpg', 'red pixels');

    $path = app(AssetMediaStore::class)->store($this->run, 'smart-import/1/media/red.jpg');

    $asset = Asset::query()->where('path', $path)->firstOrFail();

    expect($path)->toEndWith('/red.jpg')
        ->and($asset->directories()->value('name'))->toBe(config('dam.smart_import.directory'));

    Storage::disk(Directory::getAssetDisk())->assertExists($path);
    Queue::assertPushed(ProcessAssetUpload::class);
});

it('reuses the asset when the same file is imported again', function () {
    Storage::disk('public')->put('smart-import/1/media/red.jpg', 'red pixels');
    Storage::disk('public')->put('smart-import/2/media/red.jpg', 'red pixels');
    Storage::disk('public')->put('smart-import/3/media/red.jpg', 'blue pixels');

    $store = app(AssetMediaStore::class);
    $first = $store->store($this->run, 'smart-import/1/media/red.jpg');

    expect($store->store($this->run, 'smart-import/2/media/red.jpg'))->toBe($first)
        ->and($store->store($this->run, 'smart-import/3/media/red.jpg'))->not->toBe($first)
        ->and($store->stored($first))->toBe($first)
        ->and($store->stored('assets/missing.jpg'))->toBeNull();
});

it('refuses files the asset library forbids', function () {
    Storage::disk('public')->put('smart-import/1/media/run.php', '<?php echo 1;');

    expect(app(AssetMediaStore::class)->store($this->run, 'smart-import/1/media/run.php'))->toBeNull();
});

it('is not allowed without the asset upload permission', function () {
    $role = Role::factory()->create(['permission_type' => 'custom', 'permissions' => ['dam']]);

    $this->actingAs(Admin::factory()->create(['role_id' => $role->id]), 'admin');

    expect(app(AssetMediaStore::class)->isAllowed())->toBeFalse();
});

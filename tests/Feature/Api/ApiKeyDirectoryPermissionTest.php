<?php

use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Webkul\AdminApi\Models\Apikey;
use Webkul\DAM\Jobs\DeleteDirectory as DeleteDirectoryJob;
use Webkul\DAM\Models\Asset;
use Webkul\DAM\Models\AssetResourceMapping;
use Webkul\DAM\Models\Directory;
use Webkul\DAM\Repositories\DirectoryApiKeyPermissionRepository;
use Webkul\DAM\Services\DirectoryPermissionService;
use Webkul\User\Models\Admin;
use Webkul\User\Models\Role;

beforeEach(function () {
    Storage::fake(Directory::getAssetDisk());

    $this->parent = Directory::create(['name' => 'KeyParent', 'parent_id' => null]);
    $this->granted = Directory::create(['name' => 'KeyGranted', 'parent_id' => $this->parent->id]);
    $this->child = Directory::create(['name' => 'KeyChild', 'parent_id' => $this->granted->id]);
    $this->denied = Directory::create(['name' => 'KeyDenied', 'parent_id' => $this->parent->id]);

    foreach (['parent', 'granted', 'child', 'denied'] as $name) {
        $asset = Asset::factory()->create();
        $asset->directories()->attach($this->{$name}->id);
        $this->{$name.'Asset'} = $asset;
    }

    $this->withHeaders($this->getAuthenticationHeaders());
    $this->apiKey = Apikey::latest('id')->first();

    Admin::findOrFail($this->apiKey->admin_id)->update(['role_id' => null]);

    $this->limitKey = function (array $ids, bool $inherit = false, bool $all = false) {
        app(DirectoryApiKeyPermissionRepository::class)->sync($this->apiKey->id, $all, $inherit, $ids);
        app(DirectoryPermissionService::class)->flush();
    };
});

function keyAssetIds(): array
{
    return collect(test()->getJson(route('admin.api.dam.assets.index', ['limit' => 100]))->assertOk()->json('data'))
        ->pluck('id')->all();
}

it('keeps every directory for a key without directory settings', function () {
    $this->getJson(route('admin.api.dam.assets.show', $this->deniedAsset->id))->assertOk();
    $this->getJson(route('admin.api.dam.directory.get', $this->denied->id))->assertOk();
});

it('keeps every directory for a key set to all directories', function () {
    ($this->limitKey)([], all: true);

    $this->getJson(route('admin.api.dam.assets.show', $this->deniedAsset->id))->assertOk();
});

it('limits a key whose owner has no role to the chosen directories', function () {
    ($this->limitKey)([$this->granted->id]);

    expect(keyAssetIds())->toBe([$this->grantedAsset->id]);

    $this->getJson(route('admin.api.dam.assets.show', $this->grantedAsset->id))->assertOk();
    $this->getJson(route('admin.api.dam.assets.show', $this->deniedAsset->id))->assertForbidden();
    $this->deleteJson(route('admin.api.dam.assets.destroy', $this->deniedAsset->id))->assertForbidden();
    $this->getJson(route('admin.api.dam.directory.get', $this->denied->id))->assertForbidden();
    $this->putJson(route('admin.api.dam.directory.update', $this->denied->id), ['name' => 'Nope'])->assertForbidden();
});

it('includes sub-directories only when they are inherited', function () {
    ($this->limitKey)([$this->granted->id]);
    $this->getJson(route('admin.api.dam.assets.show', $this->childAsset->id))->assertForbidden();

    ($this->limitKey)([$this->granted->id], inherit: true);
    $this->getJson(route('admin.api.dam.assets.show', $this->childAsset->id))->assertOk();
});

it('grants nothing for an empty selection', function () {
    ($this->limitKey)([]);

    expect(keyAssetIds())->toBe([]);
});

it('never reaches beyond the role of the owner', function () {
    $role = Role::factory()->create(['permission_type' => 'custom', 'permissions' => []]);
    Admin::findOrFail($this->apiKey->admin_id)->update(['role_id' => $role->id]);

    foreach ([$this->granted->id, $this->child->id] as $id) {
        DB::table('dam_directory_role')->insert(['role_id' => $role->id, 'directory_id' => $id]);
    }

    ($this->limitKey)([$this->granted->id, $this->denied->id]);

    expect(keyAssetIds())->toBe([$this->grantedAsset->id]);
});

it('hides the assets and other children of a parent that is only visible', function () {
    ($this->limitKey)([$this->granted->id]);

    $response = $this->getJson(route('admin.api.dam.directory.get', $this->parent->id))->assertOk();

    expect($response->json('data.assets'))->toBe([])
        ->and(array_column($response->json('data.children'), 'id'))->toBe([$this->granted->id]);

    $tree = $this->getJson(route('admin.api.dam.directory.index', ['with_assets' => 1]))->assertOk()->getContent();

    expect($tree)->toContain($this->grantedAsset->file_name)
        ->not->toContain('KeyDenied');
});

it('refuses a linked resource of an inaccessible asset', function () {
    $mapping = fn ($asset) => AssetResourceMapping::create([
        'type' => 'category', 'dam_asset_id' => $asset->id, 'related_field' => 'icon',
    ]);

    ($this->limitKey)([$this->granted->id]);

    $this->getJson(route('admin.api.dam.linked_resource.get', $mapping($this->deniedAsset)->id))->assertForbidden();
    $this->getJson(route('admin.api.dam.linked_resource.get', $mapping($this->grantedAsset)->id))->assertOk();
});

it('grants a directory created through a limited key to that key', function () {
    ($this->limitKey)([$this->granted->id]);

    $this->postJson(route('admin.api.dam.directory.store'), ['name' => 'Nope', 'parent_id' => $this->denied->id])
        ->assertForbidden();

    Storage::disk(Directory::getAssetDisk())->makeDirectory('assets/KeyParent/KeyGranted');

    $id = $this->postJson(route('admin.api.dam.directory.store'), ['name' => 'Made by key', 'parent_id' => $this->granted->id])
        ->assertCreated()->json('data.id');

    $this->assertDatabaseHas('dam_directory_api_key', ['api_key_id' => $this->apiKey->id, 'directory_id' => $id]);
});

it('refuses to delete a directory containing an inaccessible sub-directory', function () {
    Bus::fake();
    ($this->limitKey)([$this->granted->id]);

    $this->deleteJson(route('admin.api.dam.directory.delete', $this->granted->id))->assertForbidden();
    Bus::assertNotDispatched(DeleteDirectoryJob::class);

    ($this->limitKey)([$this->granted->id], inherit: true);

    $response = $this->deleteJson(route('admin.api.dam.directory.delete', $this->granted->id))->assertStatus(202);

    expect($response->json('data.assets'))->toBe([]);
    Bus::assertDispatched(DeleteDirectoryJob::class);
});

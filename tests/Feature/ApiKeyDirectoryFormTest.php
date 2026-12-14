<?php

use Webkul\AdminApi\Models\Apikey;
use Webkul\DAM\Models\Directory;
use Webkul\DAM\Repositories\DirectoryApiKeyPermissionRepository;
use Webkul\User\Models\Admin;

beforeEach(function () {
    $this->loginAsAdmin();

    $this->repository = app(DirectoryApiKeyPermissionRepository::class);
    $this->parent = Directory::create(['name' => 'FormParent', 'parent_id' => null]);
    $this->child = Directory::create(['name' => 'FormChild', 'parent_id' => $this->parent->id]);

    $this->apiKey = Apikey::factory()->create([
        'admin_id'        => Admin::factory()->create()->id,
        'permission_type' => 'all',
    ]);

    $this->save = fn (array $data) => $this->put(route('admin.configuration.integrations.update', $this->apiKey->id), [
        'name' => 'Key', 'permission_type' => 'all', ...$data,
    ])->assertRedirect()->assertSessionHasNoErrors();
});

it('shows the directory panel with all directories checked by default', function () {
    foreach ([
        route('admin.configuration.integrations.create'),
        route('admin.configuration.integrations.edit', $this->apiKey->id),
    ] as $url) {
        $html = $this->get($url)->assertOk()
            ->assertSee('dam-directory-permissions-tab', false)
            ->assertSee(trans('dam::app.admin.permissions.api-key-subtitle'))
            ->getContent();

        expect($html)->toMatch('/name="dam_all_directories"[^>]*\schecked/');
    }
});

it('saves the chosen directories when a key is updated', function () {
    ($this->save)(['dam_directory_grants_managed' => 1, 'directories' => [$this->child->id, 99999999]]);

    expect($this->repository->getGrantedIds($this->apiKey->id))->toBe([$this->child->id])
        ->and($this->repository->getSettings($this->apiKey->id)['all_directories'])->toBeFalse();

    $this->get(route('admin.configuration.integrations.edit', $this->apiKey->id))
        ->assertSee('data-explicit-grants="['.$this->child->id.']"', false);
});

it('saves the chosen directories when a key is created', function () {
    $this->post(route('admin.configuration.integrations.store'), [
        'name' => 'New key', 'permission_type' => 'all', 'dam_directory_grants_managed' => 1, 'directories' => [$this->child->id],
    ])->assertRedirect()->assertSessionHasNoErrors();

    expect($this->repository->getGrantedIds(Apikey::latest('id')->first()->id))->toBe([$this->child->id]);
});

it('stores only the topmost directories when sub-directories are inherited', function () {
    ($this->save)(['dam_directory_grants_managed' => 1, 'dam_inherit_children' => 1, 'directories' => [$this->parent->id, $this->child->id]]);

    expect($this->repository->getGrantedIds($this->apiKey->id))->toBe([$this->parent->id]);
});

it('leaves the directories alone when the panel was not submitted', function () {
    $this->repository->sync($this->apiKey->id, false, false, [$this->child->id]);

    ($this->save)([]);

    expect($this->repository->getGrantedIds($this->apiKey->id))->toBe([$this->child->id]);
});

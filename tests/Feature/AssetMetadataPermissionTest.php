<?php

use Illuminate\Support\Facades\DB;
use Webkul\DAM\Models\Asset;
use Webkul\DAM\Models\Directory;
use Webkul\DAM\Services\DirectoryPermissionService;
use Webkul\User\Models\Admin;
use Webkul\User\Models\Role;

/**
 * Logs in a custom-role admin whose DAM access is limited to one folder, and returns an asset
 * in that folder and one in a folder the role was not given.
 */
function actingAsFolderRestrictedAdmin($test): array
{
    $role = Role::factory()->create([
        'permission_type' => 'custom',
        // Every DAM permission, as in the issue's "Restricted DAM" role: only the folder access differs.
        'permissions'     => array_column(require __DIR__.'/../../src/Config/acl.php', 'key'),
    ]);

    $allowed = Directory::factory()->create(['name' => 'MetaAllowed', 'parent_id' => null]);
    $forbidden = Directory::factory()->create(['name' => 'MetaForbidden', 'parent_id' => null]);

    DB::table('dam_directory_role')->insert([
        'directory_id' => $allowed->id,
        'role_id'      => $role->id,
        'created_at'   => now(),
        'updated_at'   => now(),
    ]);

    DB::table('dam_role_settings')->updateOrInsert(
        ['role_id' => $role->id],
        ['all_directories' => false, 'inherit_children' => false, 'created_at' => now(), 'updated_at' => now()]
    );

    $allowedAsset = Asset::factory()->create(['meta_data' => ['FileName' => 'allowed.jpg', 'FileSize' => '1 KiB']]);
    $allowedAsset->directories()->attach($allowed->id);

    $forbiddenAsset = Asset::factory()->create(['meta_data' => ['FileName' => 'datasheet.pdf', 'FileSize' => '57 KiB']]);
    $forbiddenAsset->directories()->attach($forbidden->id);

    $test->actingAs(Admin::factory()->create(['role_id' => $role->id]), 'admin');
    app(DirectoryPermissionService::class)->flush();

    return [$allowedAsset, $forbiddenAsset];
}

it('refuses the metadata of an asset in a folder the user cannot access, like show does', function () {
    [, $forbiddenAsset] = actingAsFolderRestrictedAdmin($this);

    $this->getJson(route('admin.dam.assets.show', $forbiddenAsset->id))->assertForbidden();

    $this->getJson(route('admin.dam.assets.metadata', $forbiddenAsset->id))
        ->assertForbidden()
        ->assertJsonPath('success', false)
        ->assertJsonMissingPath('data');
});

it('still returns the metadata of an asset in a folder the user can access', function () {
    [$allowedAsset] = actingAsFolderRestrictedAdmin($this);

    $this->getJson(route('admin.dam.assets.metadata', $allowedAsset->id))
        ->assertOk()
        ->assertJsonPath('data.FileName', 'allowed.jpg');
});

it('returns 404 for the metadata of an unknown asset', function () {
    $this->loginAsAdmin();

    $this->getJson(route('admin.dam.assets.metadata', 999999999))
        ->assertNotFound()
        ->assertJsonPath('success', false);
});

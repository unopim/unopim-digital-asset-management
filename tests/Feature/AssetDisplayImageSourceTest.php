<?php

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Webkul\Attribute\Models\Attribute;
use Webkul\Attribute\Models\AttributeFamily;
use Webkul\DAM\Helpers\AssetHelper;
use Webkul\DAM\Models\Asset;
use Webkul\DAM\Models\Directory;
use Webkul\DAM\Services\AssetDisplayImageSource;
use Webkul\DAM\Services\DirectoryPermissionService;
use Webkul\Product\Contracts\DisplayImageSource;
use Webkul\Product\Models\Product;
use Webkul\User\Models\Admin;
use Webkul\User\Models\Role;

uses(DatabaseTransactions::class);

beforeEach(function () {
    if (! interface_exists(DisplayImageSource::class)) {
        $this->markTestSkipped('Needs the display image sources of UnoPim 3.2.');
    }

    $this->attribute = Attribute::factory()->create([
        'code'              => 'header_asset_'.Str::lower(Str::random(8)),
        'type'              => 'asset',
        'value_per_channel' => false,
        'value_per_locale'  => false,
    ]);

    $this->directory = Directory::factory()->create(['name' => 'Header'.uniqid(), 'parent_id' => null]);
});

/**
 * Create an asset stored in the directory.
 */
function headerAssetIn(Directory $directory): Asset
{
    $asset = Asset::factory()->create(['path' => 'assets/'.$directory->name.'/'.uniqid().'.jpg']);

    $asset->directories()->attach($directory->id);

    return $asset;
}

/**
 * Resolve an asset value through the DAM display image source.
 */
function headerAssetUrl(Attribute $attribute, mixed $value): ?string
{
    app(DirectoryPermissionService::class)->flush();

    return app(AssetDisplayImageSource::class)->url($attribute, $value);
}

it('registers the asset attribute type as a product display image source', function () {
    expect(config('product_display_image.asset.source'))->toBe(AssetDisplayImageSource::class);
});

it('returns the thumbnail of the first asset in the order the product stores them', function () {
    $this->loginAsAdmin();

    $first = headerAssetIn($this->directory);
    $second = headerAssetIn($this->directory);

    expect(headerAssetUrl($this->attribute, $second->id.','.$first->id))->toBe(AssetHelper::getThumbnailUrl($second->path))
        ->and(headerAssetUrl($this->attribute, [(string) $first->id, (string) $second->id]))->toBe(AssetHelper::getThumbnailUrl($first->path));
});

it('skips asset ids that no longer exist', function () {
    $this->loginAsAdmin();

    $asset = headerAssetIn($this->directory);

    expect(headerAssetUrl($this->attribute, '999999999,'.$asset->id))->toBe(AssetHelper::getThumbnailUrl($asset->path))
        ->and(headerAssetUrl($this->attribute, '999999999'))->toBeNull()
        ->and(headerAssetUrl($this->attribute, ''))->toBeNull();
});

it('does not show an asset from a directory the admin cannot open', function () {
    $restricted = headerAssetIn($this->directory);

    $granted = Directory::factory()->create(['name' => 'Granted'.uniqid(), 'parent_id' => null]);

    $visible = headerAssetIn($granted);

    $role = Role::factory()->create(['permission_type' => 'custom', 'permissions' => ['catalog.products.edit']]);

    DB::table('dam_directory_role')->insert([
        'directory_id' => $granted->id,
        'role_id'      => $role->id,
        'created_at'   => now(),
        'updated_at'   => now(),
    ]);

    $this->actingAs(Admin::factory()->create(['role_id' => $role->id]), 'admin');

    expect(headerAssetUrl($this->attribute, (string) $restricted->id))->toBeNull()
        ->and(headerAssetUrl($this->attribute, $restricted->id.','.$visible->id))->toBe(AssetHelper::getThumbnailUrl($visible->path));
});

it('shows the asset beside the title on the product edit page of an asset only family', function () {
    $this->loginAsAdmin();

    $asset = headerAssetIn($this->directory);

    $family = AttributeFamily::factory()->create();

    AttributeFamily::factory()->linkAttributeGroupToFamily($family);
    AttributeFamily::factory()->linkStatusAndSkuToFamily($family);
    AttributeFamily::factory()->linkAttributesToFamily($family, collect([$this->attribute]));

    $product = Product::factory()->simple()->create(['attribute_family_id' => $family->id]);

    $product->values = ['common' => ['sku' => $product->sku, $this->attribute->code => (string) $asset->id]];
    $product->save();

    $content = $this->get(route('admin.catalog.products.edit', $product->id))->assertOk()->getContent();

    expect($content)->toContain('data-product-header-image')
        ->and($content)->toContain(e(AssetHelper::getThumbnailUrl($asset->path)));
});

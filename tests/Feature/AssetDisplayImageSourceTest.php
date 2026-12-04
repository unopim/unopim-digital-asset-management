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
use Webkul\Product\Enums\ProductType;
use Webkul\Product\Models\Product;
use Webkul\Product\Services\ProductDisplayImage;
use Webkul\User\Models\Admin;
use Webkul\User\Models\Role;

uses(DatabaseTransactions::class);

beforeEach(function (): void {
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
function headerAssetIn(Directory $directory, string $fileType = 'image'): Asset
{
    $asset = Asset::factory()->create(['path' => 'assets/'.$directory->name.'/'.uniqid().'.jpg', 'file_type' => $fileType]);

    $asset->directories()->attach($directory->id);

    return $asset;
}

/**
 * Sign in with a custom role granted the given directory, optionally with its subdirectories.
 */
function headerAssetRoleFor(Directory $directory, bool $inheritChildren = false): void
{
    $role = Role::factory()->create(['permission_type' => 'custom', 'permissions' => ['catalog.products.edit']]);

    DB::table('dam_directory_role')->insert([
        'directory_id' => $directory->id,
        'role_id'      => $role->id,
        'created_at'   => now(),
        'updated_at'   => now(),
    ]);

    DB::table('dam_role_settings')->updateOrInsert(
        ['role_id' => $role->id],
        ['all_directories' => false, 'inherit_children' => $inheritChildren, 'created_at' => now(), 'updated_at' => now()]
    );

    test()->actingAs(Admin::factory()->create(['role_id' => $role->id]), 'admin');
}

/**
 * Create a family holding only the given attribute, with sku and status.
 */
function headerAssetFamily(Attribute $attribute): AttributeFamily
{
    $family = AttributeFamily::factory()->create();

    AttributeFamily::factory()->linkAttributeGroupToFamily($family);
    AttributeFamily::factory()->linkStatusAndSkuToFamily($family);
    AttributeFamily::factory()->linkAttributesToFamily($family, collect([$attribute]));

    return $family->refresh();
}

/**
 * Resolve an asset value through the DAM display image source.
 */
function headerAssetUrl(Attribute $attribute, mixed $value): ?string
{
    app(DirectoryPermissionService::class)->flush();

    return app(AssetDisplayImageSource::class)->url($attribute, $value);
}

it('registers the asset attribute type as a product display image source', function (): void {
    expect(config('product_display_image.asset.source'))->toBe(AssetDisplayImageSource::class);
});

it('returns the thumbnail of the first asset in the order the product stores them', function (): void {
    $this->loginAsAdmin();

    $first = headerAssetIn($this->directory);
    $second = headerAssetIn($this->directory);

    expect(headerAssetUrl($this->attribute, $second->id.','.$first->id))->toBe(AssetHelper::getThumbnailUrl($second->path))
        ->and(headerAssetUrl($this->attribute, [(string) $first->id, (string) $second->id]))->toBe(AssetHelper::getThumbnailUrl($first->path));
});

it('skips asset ids that no longer exist', function (): void {
    $this->loginAsAdmin();

    $asset = headerAssetIn($this->directory);

    expect(headerAssetUrl($this->attribute, '999999999,'.$asset->id))->toBe(AssetHelper::getThumbnailUrl($asset->path))
        ->and(headerAssetUrl($this->attribute, '999999999'))->toBeNull()
        ->and(headerAssetUrl($this->attribute, ''))->toBeNull();
});

it('does not show an asset from a directory the admin cannot open', function (): void {
    $restricted = headerAssetIn($this->directory);

    $granted = Directory::factory()->create(['name' => 'Granted'.uniqid(), 'parent_id' => null]);

    $visible = headerAssetIn($granted);

    headerAssetRoleFor($granted);

    expect(headerAssetUrl($this->attribute, (string) $restricted->id))->toBeNull()
        ->and(headerAssetUrl($this->attribute, $restricted->id.','.$visible->id))->toBe(AssetHelper::getThumbnailUrl($visible->path));
});

it('shows the asset beside the title on the product edit page of an asset only family', function (): void {
    $this->loginAsAdmin();

    $asset = headerAssetIn($this->directory);

    $family = headerAssetFamily($this->attribute);

    $product = Product::factory()->simple()->create(['attribute_family_id' => $family->id]);

    $product->values = ['common' => ['sku' => $product->sku, $this->attribute->code => (string) $asset->id]];
    $product->save();

    $content = $this->get(route('admin.catalog.products.edit', $product->id))->assertOk()->getContent();

    expect($content)->toContain('data-product-header-image')
        ->and($content)->toContain(e(AssetHelper::getThumbnailUrl($asset->path)));
});

it('shows an asset from a subdirectory of a directory granted with its children', function (): void {
    $parent = Directory::factory()->create(['name' => 'Parent'.uniqid(), 'parent_id' => null]);

    $child = Directory::factory()->create(['name' => 'Child'.uniqid(), 'parent_id' => $parent->id]);

    $asset = headerAssetIn($child);

    headerAssetRoleFor($parent, inheritChildren: true);

    expect(headerAssetUrl($this->attribute, (string) $asset->id))->toBe(AssetHelper::getThumbnailUrl($asset->path));

    headerAssetRoleFor($parent);

    expect(headerAssetUrl($this->attribute, (string) $asset->id))->toBeNull();
});

it('skips assets that are not images', function (): void {
    $this->loginAsAdmin();

    $document = headerAssetIn($this->directory, 'document');
    $video = headerAssetIn($this->directory, 'video');
    $image = headerAssetIn($this->directory);

    expect(headerAssetUrl($this->attribute, $document->id.','.$video->id.','.$image->id))->toBe(AssetHelper::getThumbnailUrl($image->path))
        ->and(headerAssetUrl($this->attribute, (string) $document->id))->toBeNull();
});

it('reads only whole positive asset ids from a stored value', function (): void {
    $this->loginAsAdmin();

    $asset = headerAssetIn($this->directory);

    expect(headerAssetUrl($this->attribute, ' '.$asset->id.' '))->toBe(AssetHelper::getThumbnailUrl($asset->path))
        ->and(headerAssetUrl($this->attribute, $asset->id.'.5'))->toBeNull()
        ->and(headerAssetUrl($this->attribute, 'abc,-'.$asset->id.',0'))->toBeNull()
        ->and(headerAssetUrl($this->attribute, ['x', $asset->id, $asset->id]))->toBe(AssetHelper::getThumbnailUrl($asset->path));
});

it('reads the asset of the channel being edited', function (): void {
    $this->loginAsAdmin();

    $attribute = Attribute::factory()->create([
        'code'              => 'header_scoped_'.Str::lower(Str::random(8)),
        'type'              => 'asset',
        'value_per_channel' => true,
        'value_per_locale'  => false,
    ]);

    $asset = headerAssetIn($this->directory);

    $product = Product::factory()->simple()->create(['attribute_family_id' => headerAssetFamily($attribute)->id]);

    $product->values = ['common' => ['sku' => $product->sku], 'channel_specific' => ['default' => [$attribute->code => (string) $asset->id]]];
    $product->save();

    $service = app(ProductDisplayImage::class);

    $url = fn (string $channel): ?string => collect($service->candidates($product->refresh(), $channel, 'en_US'))->pluck('url')->filter()->first();

    expect($url('default'))->toBe(AssetHelper::getThumbnailUrl($asset->path))
        ->and($url('other_channel'))->toBeNull();
});

it('shows a variant asset for a product model without its own, in a few queries', function (): void {
    $this->loginAsAdmin();

    $family = headerAssetFamily($this->attribute);

    $model = Product::factory()->create(['type' => ProductType::Configurable->value, 'attribute_family_id' => $family->id]);

    $assets = collect(range(1, 30))->map(fn (): Asset => headerAssetIn($this->directory, 'document'));

    $image = headerAssetIn($this->directory);

    foreach ($assets as $asset) {
        $variant = Product::factory()->create(['type' => ProductType::Simple->value, 'parent_id' => $model->id, 'attribute_family_id' => $family->id]);

        $variant->values = ['common' => ['sku' => $variant->sku, $this->attribute->code => (string) $asset->id]];
        $variant->save();
    }

    $last = Product::factory()->create(['type' => ProductType::Simple->value, 'parent_id' => $model->id, 'attribute_family_id' => $family->id]);

    $last->values = ['common' => ['sku' => $last->sku, $this->attribute->code => (string) $image->id]];
    $last->save();

    $service = app(ProductDisplayImage::class);

    $attributes = $service->attributes($model->refresh());

    app(DirectoryPermissionService::class)->flush();

    DB::enableQueryLog();

    $url = $service->variantUrl($model, 'default', 'en_US', $attributes);

    $queries = count(DB::getQueryLog());

    DB::disableQueryLog();

    expect($url)->toBe(AssetHelper::getThumbnailUrl($image->path))
        ->and($queries)->toBeLessThan(10);
});

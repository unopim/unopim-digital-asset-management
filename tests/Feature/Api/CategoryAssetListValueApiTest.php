<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Webkul\Category\Models\Category;
use Webkul\Category\Models\CategoryField;
use Webkul\DAM\Models\Asset;

beforeEach(function () {
    $this->damResetAssetTables();

    $this->headers = $this->getAuthenticationHeaders();

    $this->fieldCode = 'qa_asset_'.Str::lower(Str::random(6));

    CategoryField::factory()->create([
        'code'   => $this->fieldCode,
        'type'   => 'asset',
        'status' => 1,
    ]);

    $this->assetA = Asset::factory()->create();
    $this->assetB = Asset::factory()->create();
});

it('saves a category whose asset value is sent as a list and links every asset', function () {
    $category = Category::factory()->create();

    $this->withHeaders($this->headers)
        ->putJson(route('admin.api.categories.update', $category->code), [
            'code'            => $category->code,
            'parent'          => null,
            'additional_data' => [
                'common'          => [$this->fieldCode => [$this->assetA->id, $this->assetB->id]],
                'locale_specific' => ['en_US' => ['name' => 'QA']],
            ],
        ])
        ->assertOk()
        ->assertJsonPath('success', true);

    $linked = DB::table('dam_asset_resource_mappings')
        ->where('category_id', $category->id)
        ->where('related_field', $this->fieldCode)
        ->pluck('dam_asset_id')
        ->map(fn ($id) => (int) $id)
        ->sort()
        ->values()
        ->all();

    expect($linked)->toBe(collect([$this->assetA->id, $this->assetB->id])->sort()->values()->all());
});

function putCategoryAssetValue(object $test, Category $category, mixed $value)
{
    return $test->withHeaders($test->headers)
        ->putJson(route('admin.api.categories.update', $category->code), [
            'code'            => $category->code,
            'parent'          => null,
            'additional_data' => [
                'common'          => [$test->fieldCode => $value],
                'locale_specific' => ['en_US' => ['name' => 'QA']],
            ],
        ]);
}

function categoryAssetLinks(Category $category, string $fieldCode): array
{
    return DB::table('dam_asset_resource_mappings')
        ->where('category_id', $category->id)
        ->where('related_field', $fieldCode)
        ->pluck('dam_asset_id')
        ->map(fn ($id) => (int) $id)
        ->sort()
        ->values()
        ->all();
}

it('returns 422 and stores nothing for a malformed asset value', function (Closure $value) {
    $category = Category::factory()->create();
    $before = $category->fresh()->additional_data;

    putCategoryAssetValue($this, $category, $value($this))
        ->assertUnprocessable()
        ->assertJsonPath('success', false)
        ->assertJsonStructure(['errors' => ['additional_data.common.'.$this->fieldCode]]);

    expect($category->fresh()->additional_data)->toEqual($before)
        ->and(categoryAssetLinks($category, $this->fieldCode))->toBe([]);
})->with([
    'nested lists'     => [fn ($t) => [[$t->assetA->id], [$t->assetB->id]]],
    'list of objects'  => [fn ($t) => [['id' => $t->assetA->id]]],
    'text'             => [fn () => 'abc'],
    'mixed list'       => [fn ($t) => [$t->assetA->id, 'x']],
    'oversized number' => [fn () => [99999999999999999999]],
    'decimal'          => [fn () => [1.5]],
    'negative'         => [fn () => [-1]],
    'boolean'          => [fn () => [true]],
]);

it('also returns 422 for a malformed asset value on create and on patch', function () {
    $this->withHeaders($this->headers)
        ->postJson(route('admin.api.categories.store'), [
            'code'            => 'qa_bad_asset_'.Str::lower(Str::random(6)),
            'parent'          => null,
            'additional_data' => [
                'common'          => [$this->fieldCode => [[1], [2]]],
                'locale_specific' => ['en_US' => ['name' => 'QA']],
            ],
        ])
        ->assertUnprocessable();

    $category = Category::factory()->create();

    $this->withHeaders($this->headers)
        ->patchJson(route('admin.api.categories.patch', $category->code), [
            'additional_data' => [
                'common'          => [$this->fieldCode => 'abc'],
                'locale_specific' => ['en_US' => ['name' => 'QA']],
            ],
        ])
        ->assertUnprocessable();
});

it('accepts a comma separated id string and a list with duplicate ids', function (Closure $value) {
    $category = Category::factory()->create();

    putCategoryAssetValue($this, $category, $value($this))->assertOk();

    expect(categoryAssetLinks($category, $this->fieldCode))->toBe([$this->assetA->id]);
})->with([
    'string' => [fn ($t) => $t->assetA->id.','.$t->assetA->id],
    'list'   => [fn ($t) => [$t->assetA->id, (string) $t->assetA->id]],
]);

it('saves an unknown but well-formed asset id without linking anything', function () {
    $category = Category::factory()->create();

    putCategoryAssetValue($this, $category, [99999999])->assertOk();

    expect(categoryAssetLinks($category, $this->fieldCode))->toBe([]);
});

it('never sends a non-integer id to the asset query when stored data is malformed', function () {
    $category = Category::factory()->create();

    $category->additional_data = ['common' => [$this->fieldCode => [[1], ['id' => 2], 'abc', '1.0E+20', '99999999999999999999', $this->assetA->id]]];
    $category->save();

    $bindings = [];
    DB::listen(function ($query) use (&$bindings): void {
        if (str_contains($query->sql, 'dam_assets')) {
            array_push($bindings, ...$query->bindings);
        }
    });

    app(Webkul\DAM\Listeners\Category::class)->afterUpdateOrCreate($category->fresh());

    expect($bindings)->not->toBeEmpty()
        ->and(collect($bindings)->every(fn ($binding) => is_int($binding)))->toBeTrue()
        ->and(categoryAssetLinks($category, $this->fieldCode))->toBe([$this->assetA->id]);
});

it('keeps the asset linked when a patch updates the category without removing the asset', function (Closure $common) {
    $category = Category::factory()->create();

    putCategoryAssetValue($this, $category, (string) $this->assetA->id)->assertOk();

    $this->withHeaders($this->headers)
        ->patchJson(route('admin.api.categories.patch', $category->code), [
            'additional_data' => [
                ...$common($this),
                'locale_specific' => ['en_US' => ['name' => 'QA new']],
            ],
        ])
        ->assertOk();

    expect($category->fresh()->additional_data['locale_specific']['en_US']['name'])->toBe('QA new')
        ->and(categoryAssetLinks($category, $this->fieldCode))->toBe([$this->assetA->id])
        ->and($this->assetA->resources()->exists())->toBeTrue();
})->with([
    'asset field not sent'  => [fn () => []],
    'same asset sent again' => [fn ($t) => ['common' => [$t->fieldCode => (string) $t->assetA->id]]],
]);

it('links the new asset and unlinks the old one when a patch changes the asset', function () {
    $category = Category::factory()->create();

    putCategoryAssetValue($this, $category, (string) $this->assetA->id)->assertOk();

    $this->withHeaders($this->headers)
        ->patchJson(route('admin.api.categories.patch', $category->code), [
            'additional_data' => [
                'common'          => [$this->fieldCode => (string) $this->assetB->id],
                'locale_specific' => ['en_US' => ['name' => 'QA']],
            ],
        ])
        ->assertOk();

    expect(categoryAssetLinks($category, $this->fieldCode))->toBe([$this->assetB->id]);
});

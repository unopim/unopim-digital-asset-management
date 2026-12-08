<?php

use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Webkul\Category\Models\Category;
use Webkul\Category\Models\CategoryField;
use Webkul\Category\Validator\Catalog\CategoryRequestValidator;
use Webkul\DAM\Models\Asset;
use Webkul\DAM\Validators\Catalog\CategoryRequestValidator as DamCategoryRequestValidator;

beforeEach(function () {
    $this->damResetAssetTables();

    $this->fieldCode = 'qa_asset_'.Str::lower(Str::random(6));

    CategoryField::factory()->create([
        'code'   => $this->fieldCode,
        'type'   => 'asset',
        'status' => 1,
    ]);
});

function adminCategoryAssetPayload(Category $category, string $fieldCode, mixed $value): array
{
    return [
        'code'            => $category->code,
        'additional_data' => [
            'common'          => [$fieldCode => $value],
            'locale_specific' => ['en_US' => ['name' => 'QA']],
        ],
    ];
}

it('validates asset fields on the admin category form', function () {
    $category = Category::factory()->create();
    $validator = app(CategoryRequestValidator::class);

    expect($validator)->toBeInstanceOf(DamCategoryRequestValidator::class);

    try {
        $validator->validate(adminCategoryAssetPayload($category, $this->fieldCode, ['1', 'not-an-id']), $category->id);

        $this->fail('A malformed asset value must not pass the admin category validator.');
    } catch (ValidationException $e) {
        $key = 'additional_data[common]['.$this->fieldCode.']';

        expect($e->errors())->toHaveKey($key)
            ->and(implode(' ', $e->errors()[$key]))->toContain('must be an asset ID or a list of asset IDs');
    }
});

it('accepts asset ids posted by the admin category form', function () {
    $category = Category::factory()->create();
    $asset = Asset::factory()->create();

    expect(app(CategoryRequestValidator::class)->validate(adminCategoryAssetPayload($category, $this->fieldCode, [(string) $asset->id]), $category->id))->toBe([]);
});

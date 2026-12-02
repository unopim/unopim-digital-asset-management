<?php

namespace Webkul\DAM\Rules;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\DB;
use Webkul\Attribute\Contracts\Attribute;
use Webkul\DAM\Repositories\AssetRepository;
use Webkul\DAM\Services\DirectoryPermissionService;
use Webkul\DAM\Support\AssetIds;
use Webkul\DAM\Traits\CollectsAssetIds;
use Webkul\Product\Repositories\ProductRepository;

class AssetRule implements ValidationRule
{
    use CollectsAssetIds;

    public function __construct(
        protected Attribute $productAttribute,
        protected ?int $productId = null,
    ) {}

    /**
     * Already-stored ids are accepted; unknown and inaccessible ids share one message so restricted assets cannot be probed.
     */
    public function validate(string $attribute, mixed $value, \Closure $fail): void
    {
        if (! AssetIds::isWellFormed($value)) {
            $fail(trans('dam::app.admin.validation.asset.invalid-format'));

            return;
        }

        $ids = AssetIds::parse($value);

        if ($this->productAttribute->is_required && $ids === []) {
            $fail(trans('dam::app.admin.validation.asset.required'));
        }

        $newIds = array_values(array_diff($ids, $this->storedAssetIds()));

        if ($newIds === []) {
            return;
        }

        if (! $this->allReferenceAccessibleAssets($newIds)) {
            $fail(trans('dam::app.admin.validation.asset.invalid'));
        }
    }

    /**
     * @param  list<int>  $ids
     */
    protected function allReferenceAccessibleAssets(array $ids): bool
    {
        if (resolve(AssetRepository::class)->findWhereIn('id', $ids)->count() !== count($ids)) {
            return false;
        }

        $permissions = resolve(DirectoryPermissionService::class);

        if ($permissions->bypass()) {
            return true;
        }

        $granted = $permissions->directlyGrantedIds();

        if ($granted === []) {
            return false;
        }

        return DB::table('dam_asset_directory')
            ->whereIn('asset_id', $ids)
            ->whereIn('directory_id', $granted)
            ->distinct()
            ->count('asset_id') === count($ids);
    }

    /**
     * @return list<int>
     */
    protected function storedAssetIds(): array
    {
        if (! $this->productId) {
            return [];
        }

        $values = (array) (resolve(ProductRepository::class)->find($this->productId)?->values ?? []);

        return $this->collectAssetIdsAcrossScopes($values, $this->productAttribute->code);
    }
}

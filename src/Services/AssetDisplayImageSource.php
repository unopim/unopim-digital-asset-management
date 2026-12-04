<?php

namespace Webkul\DAM\Services;

use Illuminate\Database\Eloquent\Builder;
use Webkul\Attribute\Contracts\Attribute;
use Webkul\DAM\Helpers\AssetHelper;
use Webkul\DAM\Repositories\AssetRepository;
use Webkul\Product\Contracts\DisplayImageSource;

class AssetDisplayImageSource implements DisplayImageSource
{
    public function __construct(
        protected AssetRepository $assetRepository,
        protected DirectoryPermissionService $permissionService,
    ) {}

    /**
     * Return the thumbnail URL of the first linked asset the admin may see.
     */
    public function url(Attribute $attribute, mixed $value): ?string
    {
        $ids = array_values(array_filter(
            array_map('intval', is_array($value) ? $value : explode(',', (string) $value)),
            fn (int $id): bool => $id > 0,
        ));

        if ($ids === []) {
            return null;
        }

        $query = $this->assetRepository->getModel()->newQuery()->whereIn('id', $ids);

        if (! $this->permissionService->bypass()) {
            $query->whereHas(
                'directories',
                fn (Builder $directories): Builder => $directories->whereIn('dam_directories.id', $this->permissionService->directlyGrantedIds())
            );
        }

        $paths = $query->pluck('path', 'id');

        foreach ($ids as $id) {
            if (! empty($paths[$id])) {
                return AssetHelper::getThumbnailUrl($paths[$id]);
            }
        }

        return null;
    }
}

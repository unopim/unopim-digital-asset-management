<?php

namespace Webkul\DAM\Services;

use Webkul\Attribute\Contracts\Attribute;
use Webkul\DAM\Helpers\AssetHelper;
use Webkul\DAM\Repositories\AssetRepository;
use Webkul\Product\Contracts\DisplayImageSource;
use Webkul\Product\Contracts\PreloadsDisplayImages;

class AssetDisplayImageSource implements DisplayImageSource, PreloadsDisplayImages
{
    /**
     * Paths of visible image assets already looked up, keyed by asset id; null marks one that is missing, hidden or not an image.
     *
     * @var array<int, string|null>
     */
    protected array $paths = [];

    public function __construct(protected AssetRepository $assetRepository) {}

    /**
     * Look up the image assets of many stored values in one query.
     *
     * @param  array<int, mixed>  $values
     */
    public function preload(Attribute $attribute, array $values): void
    {
        $this->load(array_merge(...array_map(fn (mixed $value): array => $this->ids($value), $values)));
    }

    /**
     * Return the thumbnail URL of the first linked image asset the admin may see.
     */
    public function url(Attribute $attribute, mixed $value): ?string
    {
        $ids = $this->ids($value);

        $this->load($ids);

        foreach ($ids as $id) {
            if ($this->paths[$id] ?? null) {
                return AssetHelper::getThumbnailUrl($this->paths[$id]);
            }
        }

        return null;
    }

    /**
     * Read the asset ids of a stored value in their saved order.
     *
     * @return list<int>
     */
    protected function ids(mixed $value): array
    {
        $ids = [];

        foreach (is_array($value) ? $value : explode(',', (string) $value) as $id) {
            $id = is_string($id) ? trim($id) : $id;

            if (is_numeric($id) && (int) $id > 0 && (string) (int) $id === (string) $id) {
                $ids[(int) $id] = (int) $id;
            }
        }

        return array_values($ids);
    }

    /**
     * Fetch the paths of the given assets that are not looked up yet.
     *
     * @param  array<int, int>  $ids
     */
    protected function load(array $ids): void
    {
        $missing = array_values(array_diff(array_unique($ids), array_keys($this->paths)));

        if ($missing === []) {
            return;
        }

        $paths = $this->assetRepository->visibleQuery($missing)
            ->where('file_type', 'image')
            ->pluck('path', 'id');

        foreach ($missing as $id) {
            $this->paths[$id] = $paths[$id] ?? null;
        }
    }
}

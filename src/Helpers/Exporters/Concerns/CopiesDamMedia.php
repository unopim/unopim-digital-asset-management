<?php

namespace Webkul\DAM\Helpers\Exporters\Concerns;

use Illuminate\Support\Facades\Storage;
use Webkul\DAM\Support\AssetBundleWriter;

/**
 * Streams DAM asset media for the product and category exporters; other media types are left to core.
 */
trait CopiesDamMedia
{
    protected const PUBLIC_URL_PROVIDER = 'Webkul\PublicUrl\Providers\PublicUrlServiceProvider';

    protected ?AssetBundleWriter $assetBundleWriter = null;

    public function copyMedia(string $sourcePath, string $destinationPath, bool $isAssetField = false): void
    {
        if (! $isAssetField) {
            parent::copyMedia($sourcePath, $destinationPath);

            return;
        }

        $this->assetBundleWriter()->write($sourcePath, $destinationPath);
    }

    public function makePublicUrlMedia(string $filePath, bool $isAssetField = false): string
    {
        if ($isAssetField) {
            return route('admin.dam.file.fetch', ['path' => $filePath]);
        }

        return Storage::url($filePath);
    }

    /**
     * Whether media is exported as URLs. Only the Public URL module offers that option, so a job
     * saved with it while the module was installed exports media in the bundle once it is gone,
     * instead of links that only an admin session can open.
     */
    protected function exportsMediaAsUrls(array $filters): bool
    {
        return ($filters['media_source_type'] ?? null) === 'url'
            && app()->getProvider(self::PUBLIC_URL_PROVIDER) !== null;
    }

    protected function assetBundleWriter(): AssetBundleWriter
    {
        return $this->assetBundleWriter ??= app(AssetBundleWriter::class);
    }
}

<?php

namespace Webkul\DAM\Traits;

use Webkul\DAM\Support\AssetIds;

trait CollectsAssetIds
{
    /**
     * Reads every scope because a queued import has no request channel or locale to narrow it to.
     * Values that are not a valid asset id (nested lists, objects, text, decimals, out-of-range numbers)
     * are dropped, so they never reach a bigint query.
     *
     * @return list<int>
     */
    protected function collectAssetIdsAcrossScopes(array $values, string $fieldCode): array
    {
        $collected = [];

        $harvest = function ($value) use (&$collected): void {
            foreach (AssetIds::parse($value) as $assetId) {
                $collected[$assetId] = $assetId;
            }
        };

        $harvest($values['common'][$fieldCode] ?? null);

        foreach ((array) ($values['locale_specific'] ?? []) as $localeValues) {
            $harvest(is_array($localeValues) ? ($localeValues[$fieldCode] ?? null) : null);
        }

        foreach ((array) ($values['channel_specific'] ?? []) as $channelValues) {
            $harvest(is_array($channelValues) ? ($channelValues[$fieldCode] ?? null) : null);
        }

        foreach ((array) ($values['channel_locale_specific'] ?? []) as $channelValues) {
            foreach ((array) $channelValues as $localeValues) {
                $harvest(is_array($localeValues) ? ($localeValues[$fieldCode] ?? null) : null);
            }
        }

        return array_values($collected);
    }
}

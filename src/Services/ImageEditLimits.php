<?php

namespace Webkul\DAM\Services;

use Webkul\DAM\Models\DamConfiguration;

/**
 * Size limits for the image editor resize. Admins set them on the DAM configuration page; the hard
 * ceilings and the PHP memory_limit still apply so a large value cannot exhaust the worker.
 */
class ImageEditLimits
{
    public const MAX_DIMENSION_CEILING = 30000;

    public const MAX_MEGAPIXELS_CEILING = 200;

    /**
     * Rough peak bytes per pixel the driver holds for a decoded truecolor image.
     */
    private const BYTES_PER_PIXEL = 5;

    private const MEMORY_HEADROOM_BYTES = 32 * 1024 * 1024;

    public function maxDimension(): int
    {
        return $this->clamp(
            DamConfiguration::find('DAM_IMAGE_EDIT_MAX_DIMENSION')?->value,
            (int) config('dam.image_edit.max_dimension', 10000),
            self::MAX_DIMENSION_CEILING,
        );
    }

    public function maxMegapixels(): int
    {
        return $this->clamp(
            DamConfiguration::find('DAM_IMAGE_EDIT_MAX_MEGAPIXELS')?->value,
            (int) config('dam.image_edit.max_megapixels', 100),
            self::MAX_MEGAPIXELS_CEILING,
        );
    }

    public function maxPixels(): int
    {
        return $this->maxMegapixels() * 1000000;
    }

    /**
     * The largest output, in pixels, that fits in the memory PHP has left. The decoded source is already
     * counted in memory_get_usage(). Null when PHP has no memory limit.
     */
    public function memoryPixelBudget(): ?int
    {
        $limit = $this->memoryLimitBytes();

        if ($limit === null) {
            return null;
        }

        $free = $limit - memory_get_usage(true) - self::MEMORY_HEADROOM_BYTES;

        return max(0, intdiv($free, self::BYTES_PER_PIXEL));
    }

    private function clamp(mixed $configured, int $fallback, int $ceiling): int
    {
        $value = is_numeric($configured) && (int) $configured > 0 ? (int) $configured : $fallback;

        return max(1, min($value, $ceiling));
    }

    private function memoryLimitBytes(): ?int
    {
        $raw = trim((string) ini_get('memory_limit'));

        if ($raw === '' || $raw === '-1') {
            return null;
        }

        $bytes = (int) $raw;

        return match (strtolower(substr($raw, -1))) {
            'g'     => $bytes * 1024 ** 3,
            'm'     => $bytes * 1024 ** 2,
            'k'     => $bytes * 1024,
            default => $bytes,
        };
    }
}

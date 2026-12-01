<?php

namespace Webkul\DAM\Services;

use Intervention\Image\Interfaces\SizeInterface;

/**
 * Size limits for image editor resize and custom download, read from the env config
 * (DAM_IMAGE_EDIT_MAX_DIMENSION, DAM_IMAGE_EDIT_MAX_MEGAPIXELS). An env value that is not a positive
 * whole number falls back to the default, and every value is kept between the minimum and the hard
 * ceiling. The PHP memory_limit still applies on top.
 */
class ImageEditLimits
{
    public const MIN_DIMENSION = 100;

    public const DEFAULT_DIMENSION = 9000;

    public const MAX_DIMENSION_CEILING = 30000;

    public const MIN_MEGAPIXELS = 1;

    public const DEFAULT_MEGAPIXELS = 100;

    public const MAX_MEGAPIXELS_CEILING = 200;

    /**
     * Rough peak bytes per pixel the driver holds for a decoded truecolor image.
     */
    private const BYTES_PER_PIXEL = 5;

    private const MEMORY_HEADROOM_BYTES = 32 * 1024 * 1024;

    public function maxDimension(): int
    {
        return $this->resolve(
            config('dam.image_edit.max_dimension'),
            self::DEFAULT_DIMENSION,
            self::MIN_DIMENSION,
            self::MAX_DIMENSION_CEILING,
        );
    }

    public function maxMegapixels(): int
    {
        return $this->resolve(
            config('dam.image_edit.max_megapixels'),
            self::DEFAULT_MEGAPIXELS,
            self::MIN_MEGAPIXELS,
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

    /**
     * The error message for an aspect-preserving scale of $source to $width / $height that would exceed
     * the side or pixel limit, or the memory PHP has left. Null when the scale is allowed. Used by the
     * custom download, with the same limits and messages as the image editor resize.
     */
    public function scaleError(SizeInterface $source, ?int $width, ?int $height): ?string
    {
        $target = $source->scale(width: $width, height: $height);
        $targetPixels = $target->width() * $target->height();
        $maxDimension = $this->maxDimension();

        if (
            $target->width() > $maxDimension
            || $target->height() > $maxDimension
            || $targetPixels > $this->maxPixels()
        ) {
            return trans('dam::app.admin.dam.asset.edit.image-editor.error-resize-too-large', [
                'width'     => $target->width(),
                'height'    => $target->height(),
                'max'       => $maxDimension,
                'megapixel' => $this->maxMegapixels(),
            ]);
        }

        if (($budget = $this->memoryPixelBudget()) !== null && $targetPixels > $budget) {
            return trans('dam::app.admin.dam.asset.edit.image-editor.error-resize-memory', [
                'width'     => $target->width(),
                'height'    => $target->height(),
                'megapixel' => round($budget / 1000000, 1),
            ]);
        }

        return null;
    }

    /**
     * The env value when it is a positive whole number, else the default, kept within [min, ceiling].
     * A blank, zero, negative or text value never becomes the limit, so a bad .env entry cannot
     * shrink every resize to 1 px.
     */
    private function resolve(mixed $value, int $default, int $min, int $ceiling): int
    {
        $number = filter_var($value, FILTER_VALIDATE_INT);

        $limit = is_int($number) && $number > 0 ? $number : $default;

        return max($min, min($limit, $ceiling));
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

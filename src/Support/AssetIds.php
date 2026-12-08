<?php

namespace Webkul\DAM\Support;

/**
 * Reads an asset field value: one id, a comma separated string of ids, or a flat list of ids.
 * Anything that is not a positive integer within the bigint range (nested lists, objects, text,
 * decimals, booleans, oversized numbers) is not an asset id and is never sent to a query.
 */
final class AssetIds
{
    /**
     * Valid ids in their original order, without duplicates.
     *
     * @return list<int>
     */
    public static function parse(mixed $value): array
    {
        $ids = [];

        foreach (self::split($value) as $candidate) {
            $id = self::normalize($candidate);

            if ($id !== null) {
                $ids[$id] = $id;
            }
        }

        return array_values($ids);
    }

    /**
     * Whether every non-blank entry of the value is a valid asset id.
     */
    public static function isWellFormed(mixed $value): bool
    {
        foreach (self::split($value) as $candidate) {
            if (self::isBlank($candidate)) {
                continue;
            }

            if (self::normalize($candidate) === null) {
                return false;
            }
        }

        return true;
    }

    /**
     * A positive integer that fits in a bigint column, or null.
     */
    public static function normalize(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }

        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        if ($value === '' || ! ctype_digit($value)) {
            return null;
        }

        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return $id === false ? null : $id;
    }

    /**
     * Empty slots of a list ("1,,2", null, false) mean "no asset", not a malformed id.
     */
    private static function isBlank(mixed $value): bool
    {
        return $value === null || $value === false || (is_string($value) && trim($value) === '');
    }

    /**
     * @return array<int|string, mixed>
     */
    private static function split(mixed $value): array
    {
        if ($value === null || $value === '' || $value === []) {
            return [];
        }

        if (is_array($value)) {
            return $value;
        }

        if (is_string($value)) {
            return explode(',', $value);
        }

        return [$value];
    }
}

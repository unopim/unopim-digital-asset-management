<?php

namespace Webkul\DAM\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Webkul\DAM\Support\AssetIds;

/**
 * An asset field value must be an asset id, a comma separated string of ids, or a flat list of ids.
 * Nested lists, objects, text and numbers outside the bigint range are rejected.
 */
class AssetIdList implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! AssetIds::isWellFormed($value)) {
            $fail(trans('dam::app.admin.validation.asset.invalid-format'));
        }
    }
}

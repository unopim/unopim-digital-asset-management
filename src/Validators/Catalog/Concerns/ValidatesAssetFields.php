<?php

namespace Webkul\DAM\Validators\Catalog\Concerns;

use Webkul\Category\Contracts\CategoryField;
use Webkul\DAM\Providers\EventServiceProvider;
use Webkul\DAM\Rules\AssetIdList;

/**
 * Adds the asset field type, which core does not know, so a malformed asset value is a 422 instead of
 * reaching the asset mapping listener.
 */
trait ValidatesAssetFields
{
    protected function fieldTypeRules(CategoryField $field): array
    {
        $rules = parent::fieldTypeRules($field);

        if ($field->type === EventServiceProvider::ASSET_CATEGORY_FIELD_TYPE) {
            $rules[] = new AssetIdList;
        }

        return $rules;
    }
}

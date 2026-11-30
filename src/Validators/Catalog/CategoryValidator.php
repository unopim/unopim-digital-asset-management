<?php

namespace Webkul\DAM\Validators\Catalog;

use Webkul\Category\Contracts\CategoryField;
use Webkul\Category\Validator\Catalog\CategoryValidator as BaseCategoryValidator;
use Webkul\DAM\Rules\AssetIdList;

/**
 * Adds the asset field type, which core does not know, so a malformed asset value is a 422 instead of
 * reaching the asset mapping listener.
 */
class CategoryValidator extends BaseCategoryValidator
{
    protected function fieldTypeRules(CategoryField $field): array
    {
        $rules = parent::fieldTypeRules($field);

        if ($field->type === 'asset') {
            $rules[] = new AssetIdList;
        }

        return $rules;
    }
}

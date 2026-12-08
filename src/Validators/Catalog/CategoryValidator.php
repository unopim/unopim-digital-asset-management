<?php

namespace Webkul\DAM\Validators\Catalog;

use Webkul\Category\Validator\Catalog\CategoryValidator as BaseCategoryValidator;
use Webkul\DAM\Validators\Catalog\Concerns\ValidatesAssetFields;

/**
 * Category validator used by the API and data transfer, with asset field validation.
 */
class CategoryValidator extends BaseCategoryValidator
{
    use ValidatesAssetFields;
}

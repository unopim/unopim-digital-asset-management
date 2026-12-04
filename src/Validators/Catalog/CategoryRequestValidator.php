<?php

namespace Webkul\DAM\Validators\Catalog;

use Webkul\Category\Validator\Catalog\CategoryRequestValidator as BaseCategoryRequestValidator;
use Webkul\DAM\Validators\Catalog\Concerns\ValidatesAssetFields;

/**
 * Category validator used by the admin category form, with asset field validation.
 */
class CategoryRequestValidator extends BaseCategoryRequestValidator
{
    use ValidatesAssetFields;
}

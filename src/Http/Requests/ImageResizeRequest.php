<?php

namespace Webkul\DAM\Http\Requests;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Http\FormRequest;
use Webkul\DAM\Services\ImageEditLimits;

/**
 * Validates an image editor crop and resize. The route has no ACL entry of its own, so the edit
 * permission is checked here.
 */
class ImageResizeRequest extends FormRequest
{
    /**
     * Sanity bound for a crop box in source pixels. A crop only shrinks the image, so it is not held to
     * the resize limits: an oversized source can still be cropped down.
     */
    private const MAX_CROP_SIDE = 50000;

    public function authorize(): bool
    {
        return bouncer()->hasPermission('dam.asset.edit');
    }

    public function rules(ImageEditLimits $limits): array
    {
        $maxDimension = $limits->maxDimension();

        return [
            'width'     => 'nullable|integer|min:1|max:'.$maxDimension,
            'height'    => 'nullable|integer|min:1|max:'.$maxDimension,
            'crop_x'    => 'nullable|integer|min:0',
            'crop_y'    => 'nullable|integer|min:0',
            'crop_w'    => 'nullable|integer|min:1|max:'.self::MAX_CROP_SIDE,
            'crop_h'    => 'nullable|integer|min:1|max:'.self::MAX_CROP_SIDE,
            'img_nat_w' => 'nullable|integer|min:1',
            'img_nat_h' => 'nullable|integer|min:1',
        ];
    }

    /**
     * @throws AuthorizationException
     */
    protected function failedAuthorization(): void
    {
        throw new AuthorizationException(trans('dam::app.admin.permissions.unauthorized'));
    }
}

<?php

namespace Webkul\DAM\Http\Requests;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Rule;
use Webkul\DAM\Models\Asset;
use Webkul\DAM\Services\ImageEditLimits;

/**
 * Validates the size and format of an asset custom download. The route has no ACL entry of its own,
 * so the download permission is checked here.
 */
class CustomDownloadRequest extends FormRequest
{
    public function authorize(): bool
    {
        return bouncer()->hasPermission('dam.asset.download');
    }

    public function rules(ImageEditLimits $limits): array
    {
        return [
            'width'  => ['nullable', 'integer', 'min:1', 'max:'.$limits->maxDimension()],
            'height' => ['nullable', 'integer', 'min:1', 'max:'.$limits->maxDimension()],
            'format' => ['nullable', 'string', Rule::in($this->allowedFormats())],
        ];
    }

    public function attributes(): array
    {
        return [
            'width'  => trans('dam::app.admin.dam.asset.edit.custom-download.width'),
            'height' => trans('dam::app.admin.dam.asset.edit.custom-download.height'),
            'format' => trans('dam::app.admin.dam.asset.edit.custom-download.format'),
        ];
    }

    /**
     * The formats a custom download offers: the common web formats plus the asset's own extension,
     * which the "Original" option sends.
     */
    protected function allowedFormats(): array
    {
        $extension = Asset::whereKey((int) $this->route('id'))->value('extension');

        return array_values(array_unique(array_filter([
            'jpg', 'jpeg', 'png', 'webp', 'gif', 'bmp', 'avif',
            strtolower((string) $extension),
        ])));
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->query('format'))) {
            $this->merge(['format' => strtolower($this->query('format'))]);
        }
    }

    /**
     * @throws AuthorizationException
     */
    protected function failedAuthorization(): void
    {
        throw new AuthorizationException(trans('dam::app.admin.permissions.unauthorized'));
    }

    /**
     * Answers with JSON for a plain browser download too, so the page can show the reason.
     */
    protected function failedValidation(Validator $validator): void
    {
        throw new HttpResponseException(response()->json([
            'message' => $validator->errors()->first(),
            'errors'  => $validator->errors()->toArray(),
        ], 422));
    }
}

<?php

declare(strict_types=1);

namespace Webkul\DAM\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\In;
use Webkul\DAM\Services\AssetAutoTaggingService;
use Webkul\DAM\Services\ImageEditLimits;

class ConfigurationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return bouncer()->hasPermission('dam.configuration.update');
    }

    /**
     * @return array<string, array<int, string|In>>
     */
    public function rules(): array
    {
        return [
            'DAM_AI_TAGGING_PLATFORM_ID' => ['nullable', 'integer', 'exists:magic_ai_platforms,id'],
            'DAM_AI_TAGGING_MODEL'       => ['nullable', 'string', Rule::in($this->taggingModels())],
            'DAM_AI_TAGGING_MAX_TAGS'    => ['nullable', 'integer', 'min:1', 'max:20'],
            'DAM_AI_TAGGING_RATE_LIMIT'  => ['nullable', 'integer', 'min:1', 'max:120'],

            'DAM_IMAGE_EDIT_MAX_DIMENSION'  => ['nullable', 'integer', 'min:100', 'max:'.ImageEditLimits::MAX_DIMENSION_CEILING],
            'DAM_IMAGE_EDIT_MAX_MEGAPIXELS' => ['nullable', 'integer', 'min:1', 'max:'.ImageEditLimits::MAX_MEGAPIXELS_CEILING],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'DAM_AI_TAGGING_PLATFORM_ID' => trans('dam::app.admin.configuration.ai-tagging.platform.label'),
            'DAM_AI_TAGGING_MODEL'       => trans('dam::app.admin.configuration.ai-tagging.model.label'),
            'DAM_AI_TAGGING_MAX_TAGS'    => trans('dam::app.admin.configuration.ai-tagging.max-tags.label'),
            'DAM_AI_TAGGING_RATE_LIMIT'  => trans('dam::app.admin.configuration.ai-tagging.rate-limit.label'),

            'DAM_IMAGE_EDIT_MAX_DIMENSION'  => trans('dam::app.admin.configuration.image-editor.max-dimension.label'),
            'DAM_IMAGE_EDIT_MAX_MEGAPIXELS' => trans('dam::app.admin.configuration.image-editor.max-megapixels.label'),
        ];
    }

    /**
     * Models the submitted platform, or the default one, can use for tagging.
     *
     * @return list<string>
     */
    protected function taggingModels(): array
    {
        $service = resolve(AssetAutoTaggingService::class);

        $platform = $service->platformFor($this->integer('DAM_AI_TAGGING_PLATFORM_ID') ?: null);

        return $platform ? $service->taggingModels($platform) : [];
    }
}

<?php

namespace Webkul\DAM\Validators\JobInstances\Export;

use Webkul\DataTransfer\Validators\JobInstances\Default\JobValidator;

class AssetJobValidator extends JobValidator
{
    protected array $rules = [
        'filters.file_format' => 'required',
        'filters.with_media'  => 'nullable|in:1,0',
        'filters.header_row'  => 'nullable|in:1,0',
        'filters.use_labels'  => 'nullable|in:1,0',
        'filters.date_format' => 'nullable|in:Y-m-d,d-m-Y,d/m/Y,m/d/Y',
        'filters.file_path'   => 'nullable|string|max:255',
    ];

    public function __construct()
    {
        $this->attributeNames = [
            'filters.file_format' => trans('data_transfer::app.exporters.fields.file-format'),
            'filters.with_media'  => trans('data_transfer::app.exporters.fields.with-media'),
            'filters.header_row'  => trans('data_transfer::app.exporters.fields.header-row'),
            'filters.use_labels'  => trans('data_transfer::app.exporters.fields.use-labels'),
            'filters.date_format' => trans('data_transfer::app.exporters.fields.date-format'),
            'filters.file_path'   => trans('data_transfer::app.exporters.fields.file-name'),
        ];
    }
}

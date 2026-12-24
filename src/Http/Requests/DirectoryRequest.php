<?php

namespace Webkul\DAM\Http\Requests;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Webkul\DAM\Models\Directory;
use Webkul\DAM\Rules\DirectoryName;

class DirectoryRequest extends FormRequest
{
    public function rules()
    {
        return [
            'name' => [
                'required',
                'string',
                new DirectoryName,
                $this->uniqueWithinParent(...),
            ],
            'parent_id' => 'sometimes|integer|exists:dam_directories,id',
        ];
    }

    /**
     * Folder names differ only by case on case-insensitive file systems, so "Photos" and "photos" clash.
     */
    private function uniqueWithinParent(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            return;
        }

        $directoryId = $this->input('id') ?? $this->route('id');
        $parentId = $this->input('parent_id');

        if ($directoryId && $parentId === null) {
            $parentId = Directory::whereKey($directoryId)->value('parent_id');
        }

        $exists = Directory::query()
            ->where('parent_id', $parentId ?? 1)
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($value)])
            ->when($directoryId, fn ($query) => $query->whereKeyNot($directoryId))
            ->exists();

        if ($exists) {
            $fail(trans('dam::app.admin.dam.index.directory.name-unique'));
        }
    }
}

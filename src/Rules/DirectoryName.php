<?php

namespace Webkul\DAM\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A folder name that is safe as a path segment on Windows, Linux and S3: letters of any language,
 * digits, single spaces and - _ . ( ) &, starting with a letter or digit and not ending in a space or dot.
 */
class DirectoryName implements ValidationRule
{
    public const MAX_BYTES = 255;

    private const ALLOWED_CHARACTERS = '/^[\p{L}\p{M}\p{N} \-_.()&]+$/u';

    private const RESERVED_NAMES = '/^(con|prn|aux|nul|com[1-9]|lpt[1-9])(\..*)?$/i';

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || $value === '') {
            return;
        }

        if (strlen($value) > self::MAX_BYTES) {
            $fail(trans('dam::app.admin.dam.index.directory.name-too-long', ['max' => self::MAX_BYTES]));

            return;
        }

        if (trim($value, '.') === '') {
            $fail(trans('dam::app.admin.dam.index.directory.name-reserved'));

            return;
        }

        if (! preg_match(self::ALLOWED_CHARACTERS, $value)) {
            $fail(trans('dam::app.admin.dam.index.directory.name-invalid-characters'));

            return;
        }

        if (
            ! preg_match('/^[\p{L}\p{N}]/u', $value)
            || preg_match('/[ .]$/', $value)
            || str_contains($value, '  ')
        ) {
            $fail(trans('dam::app.admin.dam.index.directory.name-invalid-format'));

            return;
        }

        if (preg_match(self::RESERVED_NAMES, $value)) {
            $fail(trans('dam::app.admin.dam.index.directory.name-system-reserved'));
        }
    }
}

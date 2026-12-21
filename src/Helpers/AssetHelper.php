<?php

namespace Webkul\DAM\Helpers;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Webkul\DAM\Models\Directory;

class AssetHelper
{
    public const THUMBNAIL_DIRECTORY = 'thumbnails';

    public const PREVIEW_DIRECTORY = 'preview';

    /**
     * Audio-only extensions. They win over an ambiguous MIME type, because some
     * audio containers are sniffed as video (.wma is ASF, video/x-ms-asf).
     */
    public const AUDIO_EXTENSIONS = [
        'mp3', 'wav', 'aac', 'flac', 'ogg', 'oga', 'opus', 'm4a', 'wma',
        'aif', 'aiff', 'amr', 'mid', 'midi', 'au', 'snd',
    ];

    public const VIDEO_EXTENSIONS = [
        'mp4', 'm4v', 'mkv', 'avi', 'mov', 'flv', 'webm', 'wmv', '3gp',
        'mpeg', 'mpg', 'ogv', 'ts', 'm2ts', 'mts',
    ];

    protected const EXTENSION_ONLY_AMBIGUOUS = ['ts'];

    /**
     * MIME types that do not tell audio from video, so the extension decides.
     * A definite one such as video/ogg (Theora) keeps the sniffed type.
     */
    protected const AMBIGUOUS_MEDIA_MIME_TYPES = [
        'application/octet-stream',
        'application/ogg',
        'video/x-ms-asf',
        'video/mp4',
    ];

    /**
     * @return array<int, string>
     */
    public static function previewSizeDirectories(string $disk): array
    {
        return Storage::disk($disk)->directories(self::PREVIEW_DIRECTORY);
    }

    /**
     * @param  array<int, string>|null  $previewDirectories
     */
    public static function clearDerivatives(string $path, string $disk, ?array $previewDirectories = null): void
    {
        $storage = Storage::disk($disk);

        $storage->delete(self::THUMBNAIL_DIRECTORY.'/'.$path);
        $storage->delete(self::THUMBNAIL_DIRECTORY.'/'.$path.'.jpg');

        foreach ($previewDirectories ?? self::previewSizeDirectories($disk) as $sizeDirectory) {
            $storage->delete($sizeDirectory.'/'.$path);
        }
    }

    public static function getMaxUploadSizeKb(): int
    {
        $phpLimitKb = self::iniValueToKb((string) ini_get('upload_max_filesize'));
        $postLimitKb = self::iniValueToKb((string) ini_get('post_max_size'));

        $candidates = array_filter([
            $phpLimitKb ?: null,
            $postLimitKb ?: null,
        ]);

        return $candidates ? (int) min($candidates) : PHP_INT_MAX;
    }

    public static function humanReadableSize(int $kilobytes): string
    {
        if ($kilobytes >= 1024 * 1024) {
            return round($kilobytes / 1024 / 1024, 2).' GB';
        }

        if ($kilobytes >= 1024) {
            return round($kilobytes / 1024, 2).' MB';
        }

        return $kilobytes.' KB';
    }

    protected static function iniValueToKb(string $value): int
    {
        $value = trim($value);

        if ($value === '') {
            return 0;
        }

        $unit = strtolower(substr($value, -1));
        $number = (float) $value;

        return (int) match ($unit) {
            'g'     => $number * 1024 * 1024,
            'm'     => $number * 1024,
            'k'     => $number,
            default => ((float) $value) / 1024,
        };
    }

    public static function getFileType(UploadedFile $file): string
    {
        $mimeType = (string) $file->getMimeType();

        $ext = strtolower($file->getClientOriginalExtension());

        if (str_starts_with($mimeType, 'image/')) {
            return 'image';
        }

        $isAmbiguous = in_array($mimeType, self::AMBIGUOUS_MEDIA_MIME_TYPES, true);

        if ($isAmbiguous && in_array($ext, self::AUDIO_EXTENSIONS, true)) {
            return 'audio';
        }

        if (str_starts_with($mimeType, 'video/')) {
            return 'video';
        }

        if (str_starts_with($mimeType, 'audio/')) {
            return 'audio';
        }

        if ($isAmbiguous && in_array($ext, self::VIDEO_EXTENSIONS, true)) {
            return 'video';
        }

        return 'document';
    }

    /**
     * The file type for an extension alone. An extension shared by media and source code
     * (.ts is MPEG-TS or TypeScript) is left unspecified, so callers fall back to the MIME type.
     */
    public static function getFileTypeUsingExtension(string $extension): string
    {
        $extension = strtolower($extension);

        if (in_array($extension, self::EXTENSION_ONLY_AMBIGUOUS, true)) {
            return 'unspecified';
        }

        $imageExtensions = ['jpg', 'jpeg', 'png', 'gif', 'svg', 'bmp', 'webp', 'tiff', 'tif', 'jfif'];
        $documentExtensions = ['pdf', 'doc', 'docx', 'txt', 'rtf', 'odt'];
        $spreadsheetExtensions = ['xls', 'xlsx', 'ods', 'csv'];

        if (in_array($extension, $imageExtensions)) {
            return 'image';
        } elseif (in_array($extension, self::VIDEO_EXTENSIONS, true)) {
            return 'video';
        } elseif (in_array($extension, self::AUDIO_EXTENSIONS, true)) {
            return 'audio';
        } elseif (in_array($extension, $spreadsheetExtensions)) {
            return 'sheet';
        } elseif (in_array($extension, $documentExtensions)) {
            return 'file';
        } else {
            return 'unspecified';
        }
    }

    public static function getDisplayFileName(string $fileName): string
    {
        if (strlen($fileName) > 29) {
            $fileName = substr($fileName, 0, 20).'...'.substr($fileName, strrpos($fileName, '.'));
        }

        return $fileName;
    }

    /**
     * Stamps the file's mtime into the URL so a replaced binary is fetched fresh instead of served from cache.
     */
    public static function getThumbnailUrl(string $path): string
    {
        return route('admin.dam.file.thumbnail', [
            'path' => urlencode($path),
            'v'    => self::getRenderVersion($path),
        ]);
    }

    /**
     * S3 is left unstamped: its media is served from the bucket or through an already signed URL.
     */
    public static function getRenderVersion(string $path): ?int
    {
        $disk = Directory::getAssetDisk();

        if ($disk === Directory::ASSETS_DISK_AWS) {
            return null;
        }

        try {
            return Storage::disk($disk)->lastModified($path) ?: null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Delete stored thumbnails and previews for the given asset paths.
     */
    public static function clearImageRenderCache(string $disk, string ...$paths): void
    {
        $storage = Storage::disk($disk);
        $previewDirectories = $storage->directories('preview');

        foreach ($paths as $path) {
            $storage->delete('thumbnails/'.$path);

            foreach ($previewDirectories as $directory) {
                $storage->delete($directory.'/'.$path);
            }
        }
    }

    public static function getPreviewUrl(string $path, ?int $size = null): string
    {
        $previewUrl = route('admin.dam.file.preview', [
            'path' => urlencode($path),
            'size' => $size,
            'v'    => self::getRenderVersion($path),
        ]);

        $disk = Directory::getAssetDisk();

        if ($disk !== Directory::ASSETS_DISK_AWS) {
            return $previewUrl;
        }

        $awsDisk = Storage::disk($disk);

        if ($awsDisk->exists($path) && self::isSupportedMediaFile($awsDisk->mimeType($path))) {
            try {
                $visibility = $awsDisk->getVisibility($path);

                if ($visibility === 'public') {
                    return $awsDisk->url($path);
                }

                return $awsDisk->temporaryUrl($path, now()->addMinutes(10));
            } catch (\Throwable $exception) {
                return $previewUrl;
            }
        }

        return $previewUrl;
    }

    public static function isSupportedMediaFile($mimeType)
    {
        return Str::startsWith($mimeType, 'image/') ||
            Str::startsWith($mimeType, 'application/pdf') ||
            Str::startsWith($mimeType, 'video/') ||
            Str::startsWith($mimeType, 'audio/');
    }

    public static function isInlineSafeMime(?string $mimeType): bool
    {
        $mimeType = strtolower(trim((string) $mimeType));

        if ($mimeType === '') {
            return false;
        }

        if ($mimeType === 'image/svg+xml') {
            return true;
        }

        return Str::startsWith($mimeType, ['image/', 'video/', 'audio/', 'application/pdf']);
    }

    public static function assetResponseHeaders(): array
    {
        return [
            'X-Content-Type-Options'  => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; img-src 'self' data:; media-src 'self'; style-src 'unsafe-inline'; object-src 'none'; frame-ancestors 'self'",
        ];
    }

    /**
     * Includes alternate PHP handler suffixes, which `AddHandler php-script .php5` executes like `.php`.
     */
    public const FORBIDDEN_EXTENSIONS = [
        'php',
        'php3',
        'php4',
        'php5',
        'php7',
        'php8',
        'phps',
        'pht',
        'phtm',
        'phtml',
        'phar',
        'inc',
        'js',
        'mjs',
        'cjs',
        'py',
        'sh',
        'bash',
        'bat',
        'cmd',
        'pl',
        'cgi',
        'asp',
        'aspx',
        'asa',
        'asax',
        'ascx',
        'ashx',
        'asmx',
        'cfm',
        'cfml',
        'jsp',
        'jspx',
        'jspf',
        'exe',
        'msi',
        'com',
        'scr',
        'dll',
        'so',
        'dylib',
        'rb',
        'jar',
        'war',
        'ps1',
        'psm1',
        'vbs',
        'vbe',
        'wsf',
        'wsh',
        'jse',
        'reg',
        'lnk',
        'html',
        'htm',
        'xhtml',
        'shtml',
        'hta',
        'svgz',
        'zip',
        'rar',
        '7z',
        'tar',
        'gz',
        'tgz',
        'bz2',
        'xz',
        'iso',
        'dmg',
        'cab',
    ];

    /**
     * Lists `text/x-php` too: libmagic reports it for a plain `<?php` script.
     */
    public const FORBIDDEN_MIME_TYPES = [
        'application/x-php',
        'text/x-php',
        'application/x-httpd-php',
        'application/x-httpd-php-source',
        'application/x-javascript',
        'text/javascript',
        'application/javascript',
        'text/x-python',
        'application/x-python-code',
        'application/x-sh',
        'text/x-sh',
        'text/x-shellscript',
        'application/x-shellscript',
        'application/x-bat',
        'application/x-msdos-program',
        'application/x-perl',
        'text/x-perl',
        'application/x-cgi',
        'text/x-asp',
        'application/x-aspx',
        'application/x-jsp',
        'application/x-msdownload',
        'application/x-dosexec',
        'application/x-executable',
        'application/x-sharedlib',
        'application/x-mach-binary',
        'application/java-archive',
        'application/x-java-applet',
        'application/x-ruby',
        'text/x-ruby',
        'text/html',
        'application/xhtml+xml',
        'application/zip',
        'application/x-rar-compressed',
        'application/vnd.rar',
        'application/x-7z-compressed',
        'application/x-tar',
        'application/gzip',
        'application/x-gzip',
        'application/x-bzip2',
        'application/x-xz',
    ];

    /**
     * Types libmagic falls back to for short or unrecognised payloads, so they cannot contradict a declared extension.
     */
    private const INCONCLUSIVE_MIME_TYPES = [
        'text/plain',
        'application/octet-stream',
        'application/x-empty',
        'inode/x-empty',
    ];

    /**
     * Office and PDF are absent: their detected types vary too much across libmagic builds to gate on.
     */
    private const EXTENSION_MIME_PREFIXES = [
        'jpg'  => ['image/'],
        'jpeg' => ['image/'],
        'png'  => ['image/'],
        'gif'  => ['image/'],
        'webp' => ['image/'],
        'bmp'  => ['image/'],
        'tif'  => ['image/'],
        'tiff' => ['image/'],
        'avif' => ['image/'],
        'heic' => ['image/'],
        'heif' => ['image/'],
        'ico'  => ['image/', 'application/octet-stream'],
        'svg'  => ['image/svg+xml', 'text/xml', 'application/xml', 'text/plain'],
        'mp4'  => ['video/', 'application/mp4'],
        'mov'  => ['video/'],
        'webm' => ['video/', 'audio/'],
        'mkv'  => ['video/'],
        'avi'  => ['video/'],
        'flv'  => ['video/'],
        'wmv'  => ['video/'],
        'm4v'  => ['video/'],
        'mp3'  => ['audio/', 'application/octet-stream'],
        'wav'  => ['audio/'],
        'ogg'  => ['audio/', 'video/', 'application/ogg'],
        'flac' => ['audio/'],
        'aac'  => ['audio/'],
        'm4a'  => ['audio/', 'video/mp4'],
        'wma'  => ['audio/', 'video/x-ms-asf'],
    ];

    protected const MAX_CONTENT_SCAN_BYTES = 2 * 1024 * 1024;

    protected static function maxScanBytes(): int
    {
        $maxUploadKb = self::getMaxUploadSizeKb();

        if ($maxUploadKb <= 0 || $maxUploadKb === PHP_INT_MAX) {
            return self::MAX_CONTENT_SCAN_BYTES;
        }

        return max(self::MAX_CONTENT_SCAN_BYTES, $maxUploadKb * 1024);
    }

    public static function isForbiddenFile(?string $extension, ?string $mimeType, ?string $fileName = null, ?string $realPath = null): bool
    {
        $forbiddenExtensions = self::FORBIDDEN_EXTENSIONS;

        $forbiddenMimeTypes = self::FORBIDDEN_MIME_TYPES;

        $forbiddenFileNames = [
            '.DS_Store',
            '._.DS_Store',
            'Thumbs.db',
            'desktop.ini',
        ];

        if ($extension) {
            $extension = strtolower($extension);
        }

        if ($mimeType) {
            $mimeType = strtolower($mimeType);
        }

        if ($fileName && in_array(basename($fileName), $forbiddenFileNames, true)) {
            return true;
        }

        if (self::isPlaceholderImage($extension, $mimeType, $fileName, $realPath)) {
            return true;
        }

        if (self::hasForbiddenExtensionSegment($fileName, $forbiddenExtensions)) {
            return true;
        }

        if (($extension && in_array($extension, $forbiddenExtensions)) || ($mimeType && in_array($mimeType, $forbiddenMimeTypes))) {
            return true;
        }

        $detected = self::detectMimeType($realPath) ?: $mimeType;

        if ($detected && in_array(strtolower($detected), $forbiddenMimeTypes, true)) {
            return true;
        }

        if (self::mismatchesDeclaredExtension($extension, $detected)) {
            return true;
        }

        $detectedLower = strtolower((string) $detected);

        if (($extension === 'pdf' || $detectedLower === 'application/pdf') && self::hasPdfActiveContent($realPath)) {
            return true;
        }

        if (($extension === 'svg' || $detectedLower === 'image/svg+xml') && self::hasSvgActiveContent($realPath)) {
            return true;
        }

        if ($extension === 'csv' && self::hasCsvActiveContent($realPath)) {
            return true;
        }

        if ($extension === 'rtf' && self::hasRtfActiveContent($realPath)) {
            return true;
        }

        if (in_array($extension, ['docx', 'xlsx', 'odt', 'ods'], true) && self::hasOfficeZipMacroContent($realPath)) {
            return true;
        }

        if (in_array($extension, ['doc', 'xls'], true) && self::hasLegacyOfficeMacroContent($realPath)) {
            return true;
        }

        return self::hasExecutableContent($realPath, $extension);
    }

    protected static function readScanPrefix(string $realPath): string
    {
        $handle = @fopen($realPath, 'rb');

        if ($handle === false) {
            return '';
        }

        $limit = self::maxScanBytes();

        $size = @filesize($realPath);

        if ($size !== false) {
            $limit = min($limit, (int) $size);
        }

        if ($limit <= 0) {
            @fclose($handle);

            return '';
        }

        try {
            $buffer = '';
            $chunkSize = 1024 * 1024;

            while (strlen($buffer) < $limit && ! feof($handle)) {
                $read = @fread($handle, min($chunkSize, $limit - strlen($buffer)));

                if ($read === false || $read === '') {
                    break;
                }

                $buffer .= $read;
            }

            return $buffer;
        } finally {
            @fclose($handle);
        }
    }

    protected static function hasPdfActiveContent(?string $realPath): bool
    {
        if (! $realPath || ! is_file($realPath)) {
            return false;
        }

        $content = self::readScanPrefix($realPath);

        if ($content === '') {
            return false;
        }

        return (bool) preg_match('/\/(OpenAction|AA|JavaScript|JS|Launch)\b/', $content);
    }

    protected static function hasSvgActiveContent(?string $realPath): bool
    {
        if (! $realPath || ! is_file($realPath)) {
            return false;
        }

        $content = self::readScanPrefix($realPath);

        if ($content === '') {
            return false;
        }

        if (preg_match('/<script[\s>]/i', $content)) {
            return true;
        }

        if (preg_match('/\son\w+\s*=/i', $content)) {
            return true;
        }

        if (preg_match('/(?:href|xlink:href)\s*=\s*["\']?\s*javascript:/i', $content)) {
            return true;
        }

        return (bool) preg_match('/<foreignObject[\s>]/i', $content);
    }

    protected static function hasCsvActiveContent(?string $realPath): bool
    {
        if (! $realPath || ! is_file($realPath)) {
            return false;
        }

        $content = self::readScanPrefix($realPath);

        if ($content === '') {
            return false;
        }

        foreach (preg_split('/\r\n|\r|\n/', $content) as $line) {
            foreach (str_getcsv($line, escape: '') as $cell) {
                if (preg_match('/^[\s"\']*[=+\-@]/', (string) $cell)) {
                    return true;
                }
            }
        }

        return false;
    }

    protected static function hasRtfActiveContent(?string $realPath): bool
    {
        if (! $realPath || ! is_file($realPath)) {
            return false;
        }

        $content = self::readScanPrefix($realPath);

        if ($content === '') {
            return false;
        }

        return (bool) preg_match('/\\\\(object|objdata|objclass|objautlink|objupdate)\b/i', $content);
    }

    protected static function hasOfficeZipMacroContent(?string $realPath): bool
    {
        if (! $realPath || ! is_file($realPath) || ! class_exists(\ZipArchive::class)) {
            return false;
        }

        $zip = new \ZipArchive;

        if ($zip->open($realPath) !== true) {
            return false;
        }

        try {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = $zip->getNameIndex($i);

                if ($name === false) {
                    continue;
                }

                if (preg_match('#^(word|xl)/vbaProject\.bin$#i', $name) || str_starts_with($name, 'Basic/')) {
                    return true;
                }
            }

            foreach (['content.xml', 'settings.xml'] as $entry) {
                $xml = $zip->getFromName($entry);

                if (is_string($xml) && preg_match('/office:event-listeners|script:event-listener|vnd\.sun\.star\.script/i', $xml)) {
                    return true;
                }
            }

            return false;
        } finally {
            $zip->close();
        }
    }

    protected static function hasLegacyOfficeMacroContent(?string $realPath): bool
    {
        if (! $realPath || ! is_file($realPath)) {
            return false;
        }

        $content = self::readScanPrefix($realPath);

        if ($content === '' || ! str_starts_with($content, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1")) {
            return false;
        }

        foreach (['VBA_PROJECT', 'Macros', '_VBA_PROJECT'] as $marker) {
            if (str_contains($content, $marker) || str_contains($content, self::toUtf16Le($marker))) {
                return true;
            }
        }

        return false;
    }

    protected static function toUtf16Le(string $ascii): string
    {
        return implode('', array_map(fn (string $char) => $char."\x00", str_split($ascii)));
    }

    /**
     * Detects the type from the bytes on disk; the browser-supplied type is attacker-controlled.
     */
    protected static function detectMimeType(?string $realPath): ?string
    {
        if (! $realPath || ! is_file($realPath) || ! function_exists('finfo_open')) {
            return null;
        }

        $finfo = @finfo_open(FILEINFO_MIME_TYPE);

        if ($finfo === false) {
            return null;
        }

        try {
            $detected = @finfo_file($finfo, $realPath);

            return is_string($detected) && $detected !== '' ? strtolower($detected) : null;
        } finally {
            @finfo_close($finfo);
        }
    }

    /**
     * Rejects bytes that disagree with the claimed extension, so `adminer.php` renamed to `.jpg` is caught.
     */
    protected static function mismatchesDeclaredExtension(?string $extension, ?string $detectedMime): bool
    {
        if (! $extension || ! $detectedMime) {
            return false;
        }

        $allowedPrefixes = self::EXTENSION_MIME_PREFIXES[strtolower($extension)] ?? null;

        if ($allowedPrefixes === null) {
            return false;
        }

        if (in_array($detectedMime, self::INCONCLUSIVE_MIME_TYPES, true)) {
            return false;
        }

        foreach ($allowedPrefixes as $prefix) {
            if (str_starts_with($detectedMime, $prefix)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Scans media for long script markers only; short ones such as `<%` collide by chance in ordinary binaries.
     */
    protected static function hasExecutableContent(?string $realPath, ?string $extension): bool
    {
        if (! $realPath || ! is_file($realPath) || ! $extension) {
            return false;
        }

        if (! array_key_exists(strtolower($extension), self::EXTENSION_MIME_PREFIXES)) {
            return false;
        }

        $handle = @fopen($realPath, 'rb');

        if ($handle === false) {
            return false;
        }

        try {
            $head = (string) @fread($handle, 8192);
        } finally {
            @fclose($handle);
        }

        if ($head === '') {
            return false;
        }

        if (str_starts_with($head, '#!/')) {
            return true;
        }

        if (stripos($head, '<?php') !== false) {
            return true;
        }

        return (bool) preg_match('/<script[\s>]/i', $head);
    }

    /**
     * Checks every extension segment, because Apache's mod_mime executes `shell.php.jpg` as PHP.
     */
    protected static function hasForbiddenExtensionSegment(?string $fileName, array $forbiddenExtensions): bool
    {
        if (! $fileName) {
            return false;
        }

        $segments = explode('.', strtolower(basename(str_replace('\\', '/', $fileName))));

        array_shift($segments);

        foreach ($segments as $segment) {
            if (in_array(trim($segment, " \t\n\r\0\x0B."), $forbiddenExtensions, true)) {
                return true;
            }
        }

        return false;
    }

    public static function isPlaceholderImage(?string $extension, ?string $mimeType, ?string $fileName = null, ?string $realPath = null): bool
    {
        $isSvg = $extension === 'svg' || $mimeType === 'image/svg+xml';

        if (! $isSvg) {
            return false;
        }

        if ($fileName) {
            $stem = strtolower(pathinfo(basename($fileName), PATHINFO_FILENAME));

            if (Str::startsWith($stem, 'no-records-found')) {
                return true;
            }
        }

        if (! $realPath || ! is_file($realPath)) {
            return false;
        }

        $contents = @file_get_contents($realPath, false, null, 0, 65536);

        if ($contents === false || $contents === '') {
            return false;
        }

        $normalize = fn (string $value): string => strtolower(preg_replace('/\s+/', '', $value));

        $haystack = $normalize($contents);

        if (! str_contains($haystack, '#7c3aec')) {
            return false;
        }

        $pathSignatures = [
            'M44 88H42.908C29.868 88 23.34 88 18.812 84.808',
            'M12 48C12 44.4641 13.4046 41.0731 15.9049 38.5729',
            'M76.9143 80.5715L84.1143 87.7715',
        ];

        foreach ($pathSignatures as $signature) {
            if (str_contains($haystack, $normalize($signature))) {
                return true;
            }
        }

        return false;
    }
}

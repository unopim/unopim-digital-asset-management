<?php

namespace Webkul\DAM\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Intervention\Image\Direction;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\Encoders\AvifEncoder;
use Intervention\Image\Encoders\BmpEncoder;
use Intervention\Image\Encoders\GifEncoder;
use Intervention\Image\Encoders\JpegEncoder;
use Intervention\Image\Encoders\PngEncoder;
use Intervention\Image\Encoders\TiffEncoder;
use Intervention\Image\Encoders\WebpEncoder;
use Intervention\Image\Image;
use Intervention\Image\ImageManager;
use Laravel\Ai\Files\Image as AiImage;
use Laravel\Ai\Image as AiImageFacade;
use Webkul\DAM\Models\Asset;
use Webkul\DAM\Models\Directory;
use Webkul\DAM\Services\ImageEditLimits;
use Webkul\DAM\Traits\AssetAccessControl;
use Webkul\MagicAI\Enums\AiProvider;
use Webkul\MagicAI\Models\MagicAIPlatform;
use Webkul\MagicAI\Repository\MagicAIPlatformRepository;
use Webkul\MagicAI\Services\AIModel;
use Webkul\Webhook\Validators\SafeWebhookUrl;

class ImageEditController
{
    use AssetAccessControl;

    public function resize(Request $request, int $id): JsonResponse
    {
        abort_unless(bouncer()->hasPermission('dam.asset.edit'), 403, trans('dam::app.admin.permissions.unauthorized'));

        $this->damAuthorizeAsset($id);
        $asset = Asset::findOrFail($id);

        $limits = app(ImageEditLimits::class);
        $maxDimension = $limits->maxDimension();

        $validated = $request->validate([
            'width'      => 'nullable|integer|min:1|max:'.$maxDimension,
            'height'     => 'nullable|integer|min:1|max:'.$maxDimension,
            'crop_x'     => 'nullable|integer|min:0',
            'crop_y'     => 'nullable|integer|min:0',
            'crop_w'     => 'nullable|integer|min:1|max:50000',
            'crop_h'     => 'nullable|integer|min:1|max:50000',
            'img_nat_w'  => 'nullable|integer|min:1',
            'img_nat_h'  => 'nullable|integer|min:1',
        ]);

        $hasCrop = ! empty($validated['crop_w']) && ! empty($validated['crop_h']);
        $hasResize = ! empty($validated['width']) || ! empty($validated['height']);

        if (! $hasCrop && ! $hasResize) {
            return response()->json(['message' => trans('dam::app.admin.dam.asset.edit.image-editor.error-provide-dims')], 422);
        }

        $disk = Directory::getAssetDisk();

        $image = $this->readAssetImage($asset, $disk);
        if (! $image) {
            return response()->json(['message' => trans('dam::app.admin.dam.asset.edit.image-source-not-readable')], 422);
        }

        if ($hasCrop) {
            $scaleX = 1.0;
            $scaleY = 1.0;
            if (! empty($validated['img_nat_w']) && ! empty($validated['img_nat_h'])) {
                $scaleX = $image->width() / $validated['img_nat_w'];
                $scaleY = $image->height() / $validated['img_nat_h'];
            }

            $cropX = (int) round(($validated['crop_x'] ?? 0) * $scaleX);
            $cropY = (int) round(($validated['crop_y'] ?? 0) * $scaleY);
            $cropW = (int) round($validated['crop_w'] * $scaleX);
            $cropH = (int) round($validated['crop_h'] * $scaleY);

            $cropX = max(0, min($cropX, $image->width() - 1));
            $cropY = max(0, min($cropY, $image->height() - 1));
            $cropW = max(1, min($cropW, $image->width() - $cropX));
            $cropH = max(1, min($cropH, $image->height() - $cropY));

            $image->crop($cropW, $cropH, $cropX, $cropY);
        }

        if ($hasResize) {
            $this->assertResizeWithinLimits($image, $validated['width'] ?? null, $validated['height'] ?? null, $limits);

            try {
                $image->scale(
                    width: $validated['width'] ?? null,
                    height: $validated['height'] ?? null,
                );
            } catch (\Throwable $e) {
                Log::warning('DAM image-edit resize failed: '.$e->getMessage(), ['asset' => $asset->id]);

                return response()->json(['message' => trans('dam::app.admin.dam.asset.edit.image-editor.error-operation')], 422);
            }
        }

        $this->storeEditedImage($asset, $disk, $this->encode($image, $asset->extension));

        return response()->json(['message' => trans('dam::app.admin.dam.asset.edit.image-editor.success-updated')]);
    }

    /**
     * Rejects a resize whose aspect-preserving result would exceed the configured side or pixel limit,
     * or the memory PHP has left, before the driver allocates it.
     *
     * @throws ValidationException
     */
    private function assertResizeWithinLimits(Image $image, ?int $width, ?int $height, ImageEditLimits $limits): void
    {
        $target = $image->size()->scale(width: $width, height: $height);
        $targetPixels = $target->width() * $target->height();
        $maxDimension = $limits->maxDimension();

        $message = null;

        if (
            $target->width() > $maxDimension
            || $target->height() > $maxDimension
            || $targetPixels > $limits->maxPixels()
        ) {
            $message = trans('dam::app.admin.dam.asset.edit.image-editor.error-resize-too-large', [
                'width'     => $target->width(),
                'height'    => $target->height(),
                'max'       => $maxDimension,
                'megapixel' => $limits->maxMegapixels(),
            ]);
        } elseif (($budget = $limits->memoryPixelBudget()) !== null && $targetPixels > $budget) {
            $message = trans('dam::app.admin.dam.asset.edit.image-editor.error-resize-memory', [
                'width'     => $target->width(),
                'height'    => $target->height(),
                'megapixel' => round($budget / 1000000, 1),
            ]);
        }

        if ($message === null) {
            return;
        }

        throw ValidationException::withMessages(array_fill_keys(
            array_keys(array_filter(['width' => $width, 'height' => $height])),
            $message,
        ));
    }

    public function adjust(Request $request, int $id): JsonResponse
    {
        abort_unless(bouncer()->hasPermission('dam.asset.edit'), 403, trans('dam::app.admin.permissions.unauthorized'));

        $this->damAuthorizeAsset($id);
        $asset = Asset::findOrFail($id);

        $validated = $request->validate([
            'brightness' => 'nullable|integer|min:-100|max:100',
            'contrast'   => 'nullable|integer|min:-100|max:100',
            'sharpen'    => 'nullable|integer|min:0|max:100',
            'blur'       => 'nullable|integer|min:0|max:100',
        ]);

        $disk = Directory::getAssetDisk();

        $image = $this->readAssetImage($asset, $disk);
        if (! $image) {
            return response()->json(['message' => trans('dam::app.admin.dam.asset.edit.image-source-not-readable')], 422);
        }

        if (($validated['brightness'] ?? 0) !== 0) {
            $image->brightness((int) $validated['brightness']);
        }
        if (($validated['contrast'] ?? 0) !== 0) {
            $image->contrast((int) $validated['contrast']);
        }
        if (($validated['sharpen'] ?? 0) > 0) {
            $image->sharpen((int) $validated['sharpen']);
        }
        if (($validated['blur'] ?? 0) > 0) {
            $image->blur((int) $validated['blur']);
        }

        $this->storeEditedImage($asset, $disk, $this->encode($image, $asset->extension));

        return response()->json(['message' => trans('dam::app.admin.dam.asset.edit.image-editor.success-adjusted')]);
    }

    public function filters(Request $request, int $id): JsonResponse
    {
        abort_unless(bouncer()->hasPermission('dam.asset.edit'), 403, trans('dam::app.admin.permissions.unauthorized'));

        $this->damAuthorizeAsset($id);
        $asset = Asset::findOrFail($id);

        $validated = $request->validate([
            'greyscale' => 'nullable|boolean',
            'invert'    => 'nullable|boolean',
        ]);

        if (! ($validated['greyscale'] ?? false) && ! ($validated['invert'] ?? false)) {
            return response()->json(['message' => trans('dam::app.admin.dam.asset.edit.image-editor.error-no-filter')], 422);
        }

        $disk = Directory::getAssetDisk();

        $image = $this->readAssetImage($asset, $disk);
        if (! $image) {
            return response()->json(['message' => trans('dam::app.admin.dam.asset.edit.image-source-not-readable')], 422);
        }

        if ($validated['greyscale'] ?? false) {
            $image->grayscale();
        }
        if ($validated['invert'] ?? false) {
            $image->invert();
        }

        $this->storeEditedImage($asset, $disk, $this->encode($image, $asset->extension));

        return response()->json(['message' => trans('dam::app.admin.dam.asset.edit.image-editor.success-updated')]);
    }

    public function transform(Request $request, int $id): JsonResponse
    {
        abort_unless(bouncer()->hasPermission('dam.asset.edit'), 403, trans('dam::app.admin.permissions.unauthorized'));

        $this->damAuthorizeAsset($id);
        $asset = Asset::findOrFail($id);

        $validated = $request->validate([
            'rotation' => 'nullable|integer|in:0,90,180,270',
            'flip_h'   => 'nullable|boolean',
            'flip_v'   => 'nullable|boolean',
        ]);

        $disk = Directory::getAssetDisk();

        $image = $this->readAssetImage($asset, $disk);
        if (! $image) {
            return response()->json(['message' => trans('dam::app.admin.dam.asset.edit.image-source-not-readable')], 422);
        }

        $rotation = (int) ($validated['rotation'] ?? 0);
        if ($rotation > 0) {
            $image->rotate(-$rotation);
        }
        if (! empty($validated['flip_h'])) {
            $image->flip(Direction::HORIZONTAL);
        }
        if (! empty($validated['flip_v'])) {
            $image->flip(Direction::VERTICAL);
        }

        $this->storeEditedImage($asset, $disk, $this->encode($image, $asset->extension));

        return response()->json(['message' => trans('dam::app.admin.dam.asset.edit.image-editor.success-transformed')]);
    }

    private function readAssetImage(Asset $asset, string $disk)
    {
        try {
            $contents = Storage::disk($disk)->get($asset->path);

            return $contents === null
                ? null
                : (new ImageManager(new Driver))->decode($contents);
        } catch (\Throwable $e) {
            Log::warning('DAM image-edit read failed: '.$e->getMessage(), ['asset' => $asset->id]);

            return null;
        }
    }

    public function bgColor(Request $request, int $id): JsonResponse
    {
        abort_unless(bouncer()->hasPermission('dam.asset.edit'), 403, trans('dam::app.admin.permissions.unauthorized'));

        $this->damAuthorizeAsset($id);
        $asset = Asset::findOrFail($id);

        $validated = $request->validate([
            'color'       => ['required', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'platform_id' => 'required|integer',
            'model'       => 'required|string',
        ]);

        [$platform, $aiProvider, $error] = $this->resolveImagePlatform($validated['platform_id'], $validated['model']);
        if ($error) {
            return response()->json(['message' => $error], 422);
        }

        $color = $validated['color'];
        $instruction = "Replace the background of this image with a solid {$color} color. Keep the main subject exactly as it is, without any changes to the subject.";

        return $this->runBgEdit($asset, $platform, $aiProvider, $validated['model'], $instruction, []);
    }

    public function bgUpload(Request $request, int $id): JsonResponse
    {
        abort_unless(bouncer()->hasPermission('dam.asset.edit'), 403, trans('dam::app.admin.permissions.unauthorized'));

        $this->damAuthorizeAsset($id);
        $asset = Asset::findOrFail($id);

        $validated = $request->validate([
            'image'       => 'required|file|mimes:jpg,jpeg,png,webp,gif,bmp|max:20480',
            'platform_id' => 'required|integer',
            'model'       => 'required|string',
        ]);

        [$platform, $aiProvider, $error] = $this->resolveImagePlatform($validated['platform_id'], $validated['model']);
        if ($error) {
            return response()->json(['message' => $error], 422);
        }

        $bgTemp = tempnam(sys_get_temp_dir(), 'dam_bg_upload_');
        file_put_contents($bgTemp, file_get_contents($request->file('image')->getRealPath()));
        $instruction = 'Replace the background of the first image with the background shown in the second attached image. Preserve the main subject from the first image exactly as it is.';

        return $this->runBgEdit($asset, $platform, $aiProvider, $validated['model'], $instruction, [$bgTemp]);
    }

    public function bgAi(Request $request, int $id): JsonResponse
    {
        abort_unless(bouncer()->hasPermission('dam.asset.edit'), 403, trans('dam::app.admin.permissions.unauthorized'));

        $this->damAuthorizeAsset($id);
        $asset = Asset::findOrFail($id);

        $validated = $request->validate([
            'prompt'      => 'required|string|max:1000',
            'platform_id' => 'required|integer',
            'model'       => 'required|string',
        ]);

        [$platform, $aiProvider, $error] = $this->resolveImagePlatform($validated['platform_id'], $validated['model']);
        if ($error) {
            return response()->json(['message' => $error], 422);
        }

        $instruction = "Replace the background of this image with: {$validated['prompt']}. Preserve the main subject exactly as it is.";

        return $this->runBgEdit($asset, $platform, $aiProvider, $validated['model'], $instruction, []);
    }

    public function bgColorNormal(Request $request, int $id): JsonResponse
    {
        abort_unless(bouncer()->hasPermission('dam.asset.edit'), 403, trans('dam::app.admin.permissions.unauthorized'));

        $this->damAuthorizeAsset($id);
        $asset = Asset::findOrFail($id);

        $validated = $request->validate([
            'color' => ['required', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
        ]);

        ini_set('memory_limit', '512M');
        set_time_limit(120);

        try {
            [$tr, $tg, $tb] = $this->parseHexColor($validated['color']);

            $disk = Directory::getAssetDisk();
            $imageData = Storage::disk($disk)->get($asset->path);
            $gd = @imagecreatefromstring($imageData);

            if (! $gd) {
                return response()->json(['message' => trans('dam::app.admin.dam.asset.edit.image-editor.error-operation')], 422);
            }

            $w = imagesx($gd);
            $h = imagesy($gd);
            [$bgR, $bgG, $bgB] = $this->sampleCornerBackground($gd, $w, $h);

            $fillColor = imagecolorallocate($gd, $tr, $tg, $tb);
            $tolerance = 22;

            $this->floodFillBackground($gd, $w, $h, $bgR, $bgG, $bgB, $fillColor, $tolerance);

            ob_start();
            imagepng($gd);
            $pngData = ob_get_clean();
            imagedestroy($gd);

            $this->storeEditedImage($asset, $disk, $pngData);

            return response()->json(['message' => trans('dam::app.admin.dam.asset.edit.image-editor.success-updated')]);
        } catch (\Throwable $e) {
            if (isset($gd) && $gd) {
                imagedestroy($gd);
            }
            Log::error('bgColorNormal failed', ['asset_id' => $id, 'error' => $e->getMessage()]);

            return response()->json(['message' => trans('dam::app.admin.dam.asset.edit.image-editor.error-operation')], 422);
        }
    }

    public function bgPreview(Request $request, int $id): JsonResponse
    {
        abort_unless(bouncer()->hasPermission('dam.asset.edit'), 403, trans('dam::app.admin.permissions.unauthorized'));

        $this->damAuthorizeAsset($id);
        $asset = Asset::findOrFail($id);

        $validated = $request->validate([
            'color' => ['required', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
        ]);

        try {
            [$tr, $tg, $tb] = $this->parseHexColor($validated['color']);

            $disk = Directory::getAssetDisk();
            $imageData = Storage::disk($disk)->get($asset->path);
            $gd = @imagecreatefromstring($imageData);

            if (! $gd) {
                return response()->json(['error' => trans('dam::app.admin.dam.image-edit.cannot-decode')], 422);
            }

            $origW = imagesx($gd);
            $origH = imagesy($gd);

            if ($origW > 400) {
                $newW = 400;
                $newH = (int) round($origH * (400 / $origW));
                $thumb = imagecreatetruecolor($newW, $newH);
                imagecopyresampled($thumb, $gd, 0, 0, 0, 0, $newW, $newH, $origW, $origH);
                imagedestroy($gd);
                $gd = $thumb;
            }

            $w = imagesx($gd);
            $h = imagesy($gd);
            [$bgR, $bgG, $bgB] = $this->sampleCornerBackground($gd, $w, $h);

            $ext = strtolower(pathinfo($asset->path, PATHINFO_EXTENSION));
            $tolerance = in_array($ext, ['jpg', 'jpeg', 'jfif']) ? 40 : 22;

            $fillColor = imagecolorallocate($gd, $tr, $tg, $tb);

            $this->floodFillBackground($gd, $w, $h, $bgR, $bgG, $bgB, $fillColor, $tolerance);

            ob_start();
            imagejpeg($gd, null, 82);
            $jpegData = ob_get_clean();
            imagedestroy($gd);

            return response()->json([
                'dataUrl' => 'data:image/jpeg;base64,'.base64_encode($jpegData),
            ]);
        } catch (\Throwable $e) {
            if (isset($gd) && $gd) {
                imagedestroy($gd);
            }
            Log::error('bgPreview failed', ['asset_id' => $id, 'error' => $e->getMessage()]);

            return response()->json(['error' => trans('dam::app.admin.dam.image-edit.preview-failed')], 422);
        }
    }

    private function parseHexColor(string $hex): array
    {
        $hex = ltrim($hex, '#');

        return [
            hexdec(substr($hex, 0, 2)),
            hexdec(substr($hex, 2, 2)),
            hexdec(substr($hex, 4, 2)),
        ];
    }

    private function sampleCornerBackground($gd, int $w, int $h): array
    {
        $sumR = $sumG = $sumB = 0;
        foreach ([[0, 0], [$w - 1, 0], [0, $h - 1], [$w - 1, $h - 1]] as [$cx, $cy]) {
            $cp = imagecolorat($gd, $cx, $cy);
            $sumR += ($cp >> 16) & 0xFF;
            $sumG += ($cp >> 8) & 0xFF;
            $sumB += $cp & 0xFF;
        }

        return [(int) round($sumR / 4), (int) round($sumG / 4), (int) round($sumB / 4)];
    }

    private function floodFillBackground($gd, int $w, int $h, int $bgR, int $bgG, int $bgB, int $fillColor, int $tolerance): void
    {
        $tolSq = $tolerance * $tolerance;
        $visited = str_repeat("\0", (int) ceil($w * $h / 8));
        $stack = [];

        for ($x = 0; $x < $w; $x++) {
            foreach ([0, $h - 1] as $y) {
                $p = imagecolorat($gd, $x, $y);
                $dr = (($p >> 16) & 0xFF) - $bgR;
                $dg = (($p >> 8) & 0xFF) - $bgG;
                $db = ($p & 0xFF) - $bgB;
                if ($dr * $dr + $dg * $dg + $db * $db <= $tolSq) {
                    $stack[] = [$x, $y];
                }
            }
        }
        for ($y = 1; $y < $h - 1; $y++) {
            foreach ([0, $w - 1] as $x) {
                $p = imagecolorat($gd, $x, $y);
                $dr = (($p >> 16) & 0xFF) - $bgR;
                $dg = (($p >> 8) & 0xFF) - $bgG;
                $db = ($p & 0xFF) - $bgB;
                if ($dr * $dr + $dg * $dg + $db * $db <= $tolSq) {
                    $stack[] = [$x, $y];
                }
            }
        }

        while ($stack) {
            [$sx, $sy] = array_pop($stack);

            $sIdx = $sy * $w + $sx;
            if (ord($visited[$sIdx >> 3]) & (1 << ($sIdx & 7))) {
                continue;
            }
            $p = imagecolorat($gd, $sx, $sy);
            $dr = (($p >> 16) & 0xFF) - $bgR;
            $dg = (($p >> 8) & 0xFF) - $bgG;
            $db = ($p & 0xFF) - $bgB;
            if ($dr * $dr + $dg * $dg + $db * $db > $tolSq) {
                continue;
            }

            $x1 = $sx;
            while ($x1 > 0) {
                $i = $sy * $w + ($x1 - 1);
                if (ord($visited[$i >> 3]) & (1 << ($i & 7))) {
                    break;
                }
                $p = imagecolorat($gd, $x1 - 1, $sy);
                $dr = (($p >> 16) & 0xFF) - $bgR;
                $dg = (($p >> 8) & 0xFF) - $bgG;
                $db = ($p & 0xFF) - $bgB;
                if ($dr * $dr + $dg * $dg + $db * $db > $tolSq) {
                    break;
                }
                $x1--;
            }

            $x2 = $sx;
            while ($x2 < $w - 1) {
                $i = $sy * $w + ($x2 + 1);
                if (ord($visited[$i >> 3]) & (1 << ($i & 7))) {
                    break;
                }
                $p = imagecolorat($gd, $x2 + 1, $sy);
                $dr = (($p >> 16) & 0xFF) - $bgR;
                $dg = (($p >> 8) & 0xFF) - $bgG;
                $db = ($p & 0xFF) - $bgB;
                if ($dr * $dr + $dg * $dg + $db * $db > $tolSq) {
                    break;
                }
                $x2++;
            }

            imagefilledrectangle($gd, $x1, $sy, $x2, $sy, $fillColor);
            for ($cx = $x1; $cx <= $x2; $cx++) {
                $i = $sy * $w + $cx;
                $visited[$i >> 3] = chr(ord($visited[$i >> 3]) | (1 << ($i & 7)));
            }

            foreach ([$sy - 1, $sy + 1] as $ny) {
                if ($ny < 0 || $ny >= $h) {
                    continue;
                }
                $inSpan = false;
                for ($cx = $x1; $cx <= $x2; $cx++) {
                    $i = $ny * $w + $cx;
                    if (ord($visited[$i >> 3]) & (1 << ($i & 7))) {
                        $inSpan = false;

                        continue;
                    }
                    $p = imagecolorat($gd, $cx, $ny);
                    $dr = (($p >> 16) & 0xFF) - $bgR;
                    $dg = (($p >> 8) & 0xFF) - $bgG;
                    $db = ($p & 0xFF) - $bgB;
                    $match = $dr * $dr + $dg * $dg + $db * $db <= $tolSq;
                    if ($match && ! $inSpan) {
                        $stack[] = [$cx, $ny];
                        $inSpan = true;
                    } elseif (! $match) {
                        $inSpan = false;
                    }
                }
            }
        }
    }

    public function platforms(): JsonResponse
    {
        abort_unless(bouncer()->hasPermission('dam.asset.edit'), 403, trans('dam::app.admin.permissions.unauthorized'));

        return response()->json(['platforms' => $this->imageEditPlatforms()]);
    }

    /**
     * Image-capable active platforms with their editable models; platforms left with none are dropped.
     *
     * @return list<array<string, mixed>>
     */
    private function imageEditPlatforms(): array
    {
        return collect(resolve(MagicAIPlatformRepository::class)->getActivePlatformOptions())
            ->filter(fn (array $platform): bool => (bool) AiProvider::tryFrom($platform['provider'])?->supportsImages())
            ->map(fn (array $platform): array => [...$platform, 'models' => $this->imageEditModels($platform['models'], $platform['id'])])
            ->filter(fn (array $platform): bool => $platform['models'] !== [])
            ->values()
            ->all();
    }

    /**
     * Core's image models that can edit an attached image; core falls back to every model, chat ones included, when none look like image models.
     *
     * @param  array<int, string>  $models
     * @return list<string>
     */
    private function imageEditModels(array $models, int $platformId): array
    {
        $editable = (array) config('dam.image_edit.edit_model_patterns', []);
        $generationOnly = (array) config('dam.image_edit.generation_only_model_patterns', []);

        return array_values(array_filter(
            AIModel::filterImageModels($models, $platformId),
            fn (string $model): bool => $this->matchesAny($editable, $model) && ! $this->matchesAny($generationOnly, $model),
        ));
    }

    /**
     * @param  array<int, string>  $patterns
     */
    private function matchesAny(array $patterns, string $model): bool
    {
        return array_any($patterns, fn (string $pattern): bool => preg_match($pattern, $model) === 1);
    }

    private function resolveImagePlatform(int $platformId, string $model): array
    {
        $platform = app(MagicAIPlatformRepository::class)->findOrFail($platformId);
        $aiProvider = AiProvider::from($platform->provider);

        if (! $aiProvider->supportsImages()) {
            return [$platform, $aiProvider, trans('dam::app.admin.dam.asset.edit.image-editor.error-provider-no-images')];
        }

        if (! in_array($model, $this->imageEditModels($platform->model_list, $platform->id), true)) {
            return [$platform, $aiProvider, trans('dam::app.admin.dam.asset.edit.image-editor.error-model-no-images')];
        }

        return [$platform, $aiProvider, null];
    }

    private function runBgEdit(
        Asset $asset,
        MagicAIPlatform $platform,
        AiProvider $aiProvider,
        string $model,
        string $instruction,
        array $extraTempFiles,
    ): JsonResponse {
        $this->configureAiProvider($aiProvider, $platform);

        $assetTemp = $this->writeTempAsset($asset);
        $allTemps = array_merge([$assetTemp], $extraTempFiles);

        $manager = new ImageManager(new Driver);
        $original = $manager->decode(file_get_contents($assetTemp));
        $origW = $original->width();
        $origH = $original->height();
        $ratio = $origW > 0 && $origH > 0 ? $origW / $origH : 1.0;
        $apiSize = match (true) {
            $ratio >= 1.4  => '3:2',
            $ratio <= 0.72 => '2:3',
            default        => '1:1',
        };

        try {
            $attachments = array_map(fn (string $p) => AiImage::fromPath($p), $allTemps);

            $response = AiImageFacade::of($instruction)
                ->attachments($attachments)
                ->size($apiSize)
                ->quality('high')
                ->generate($aiProvider->toLab(), $model);
        } finally {
            foreach ($allTemps as $tmp) {
                @unlink($tmp);
            }
        }

        if (empty($response->images)) {
            return response()->json(['message' => trans('dam::app.admin.dam.asset.edit.image-editor.error-no-ai-image')], 422);
        }

        $resultData = base64_decode($response->images[0]->image);
        $resultImage = $manager->decode($resultData);

        if ($resultImage->width() !== $origW || $resultImage->height() !== $origH) {
            $resultImage->cover($origW, $origH);
        }

        $disk = Directory::getAssetDisk();
        $this->storeEditedImage($asset, $disk, $this->encode($resultImage, $asset->extension));

        return response()->json(['message' => trans('dam::app.admin.dam.asset.edit.image-editor.success-updated')]);
    }

    /** Re-validates api_url/extras.* URLs from the persisted row (SSRF defense-in-depth); bad values are dropped, not applied. */
    private function configureAiProvider(AiProvider $aiProvider, MagicAIPlatform $platform): void
    {
        $configKey = $aiProvider->configKey();

        config(["ai.providers.{$configKey}.key" => $platform->api_key]);

        if ($platform->api_url && (SafeWebhookUrl::validate($platform->api_url)['valid'] ?? false)) {
            config(["ai.providers.{$configKey}.url" => $platform->api_url]);
        }

        if ($platform->extras && is_array($platform->extras)) {
            foreach ($platform->extras as $key => $value) {
                if (is_string($value) && preg_match('#^https?://#i', $value)) {
                    if (! (SafeWebhookUrl::validate($value)['valid'] ?? false)) {
                        Log::warning('DAM MagicAI: dropped unsafe URL in platform extras.', [
                            'platform' => $platform->id,
                            'key'      => $key,
                        ]);

                        continue;
                    }
                }

                config(["ai.providers.{$configKey}.{$key}" => $value]);
            }
        }
    }

    private function writeTempAsset(Asset $asset): string
    {
        $disk = Directory::getAssetDisk();
        $data = Storage::disk($disk)->get($asset->path);
        $temp = tempnam(sys_get_temp_dir(), 'dam_asset_');
        file_put_contents($temp, $data);

        return $temp;
    }

    /**
     * Overwrites the asset file with the edited image and records its new size,
     * so file_size (and the dashboard's Storage Used) matches the file on disk.
     */
    private function storeEditedImage(Asset $asset, string $disk, string $contents): void
    {
        Storage::disk($disk)->put($asset->path, $contents);
        $this->clearCache($asset->path, $disk);

        $asset->file_size = strlen($contents);
        $asset->save();
    }

    private function clearCache(string $path, string $disk): void
    {
        Storage::disk($disk)->delete('thumbnails/'.$path);

        foreach (Storage::disk($disk)->directories('preview') as $sizeDir) {
            Storage::disk($disk)->delete($sizeDir.'/'.$path);
        }
    }

    private function encode(Image $image, string $extension): string
    {
        return match (strtolower($extension)) {
            'png'                 => $image->encode(new PngEncoder),
            'webp'                => $image->encode(new WebpEncoder),
            'gif'                 => $image->encode(new GifEncoder),
            'bmp'                 => $image->encode(new BmpEncoder),
            'tiff', 'tif'         => $image->encode(new TiffEncoder),
            'avif'                => $image->encode(new AvifEncoder),
            'jpg', 'jpeg', 'jfif' => $image->encode(new JpegEncoder),
            default               => $image->encode(new JpegEncoder),
        };
    }
}

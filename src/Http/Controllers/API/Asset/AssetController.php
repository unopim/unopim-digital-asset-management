<?php

namespace Webkul\DAM\Http\Controllers\API\Asset;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Psr\Http\Message\ResponseInterface;
use Webkul\Admin\Http\Controllers\Controller;
use Webkul\DAM\ApiDataSource\AssetDataSource;
use Webkul\DAM\Exceptions\MediaTooLargeException;
use Webkul\DAM\Filesystem\FileStorer;
use Webkul\DAM\Helpers\AssetHelper;
use Webkul\DAM\Helpers\DashboardStats;
use Webkul\DAM\Jobs\GeneratePdfThumbnail;
use Webkul\DAM\Jobs\GenerateVideoThumbnail;
use Webkul\DAM\Jobs\TagAssetWithAi;
use Webkul\DAM\Models\Asset;
use Webkul\DAM\Models\Directory;
use Webkul\DAM\Models\Tag;
use Webkul\DAM\Repositories\AssetPropertyRepository;
use Webkul\DAM\Repositories\AssetRepository;
use Webkul\DAM\Repositories\AssetTagRepository;
use Webkul\DAM\Repositories\DirectoryRepository;
use Webkul\DAM\Services\AiTaggingDispatcher;
use Webkul\DAM\Services\AssetAutoTaggingService;
use Webkul\DAM\Services\DirectoryPermissionService;
use Webkul\DAM\Services\MetadataExtractionService;
use Webkul\DAM\Traits\AssetAccessControl;
use Webkul\DAM\Traits\Directory as DirectoryTrait;
use Webkul\Webhook\Validators\SafeWebhookUrl;

class AssetController extends Controller
{
    use AssetAccessControl;
    use DirectoryTrait;

    public function __construct(
        protected AssetRepository $assetRepository,
        protected AssetTagRepository $assetTagRepository,
        protected AssetPropertyRepository $assetPropertyRepository,
        protected FileStorer $fileStorer,
        protected DirectoryRepository $directoryRepository,
        protected MetadataExtractionService $metadataExtractionService,
        protected AssetAutoTaggingService $autoTaggingService,
    ) {}

    public function index(): JsonResponse
    {
        return app(AssetDataSource::class)->toJson();
    }

    public function downloadAndConvertFiles(Request $request)
    {
        $imageUrls = $request->input('files');
        if (empty($imageUrls) || ! is_array($imageUrls)) {
            return response()->json([
                'success' => false,
                'message' => trans('dam::app.admin.dam.asset.datagrid.invalid-file-format-or-not-provided'),
            ], 422);
        }

        $newImageUrlString = $imageUrls[0];
        $newImageUrl = explode(',', $newImageUrlString);
        $newImageUrl = array_map(function ($url) {
            return trim($url, ' "');
        }, $newImageUrl);

        $maxBytes = $this->remoteDownloadMaxBytes();
        $sizeMessage = trans('dam::app.admin.dam.asset.datagrid.file-too-large', [
            'size' => $this->humanReadableSize(intdiv($maxBytes, 1024)),
        ]);

        $files = [];
        $errors = [];

        foreach ($newImageUrl as $url) {
            try {
                if (! $this->isSafeRemoteUrl($url)) {
                    $errors[] = "Blocked URL: $url";

                    continue;
                }

                $path = parse_url($url, PHP_URL_PATH);
                $fileName = basename($path);

                $extension = pathinfo($fileName, PATHINFO_EXTENSION);
                if (! $extension) {
                    $headResponse = Http::withOptions(SafeWebhookUrl::httpOptions($url))->head($url);
                    $contentType = $headResponse->header('Content-Type');
                    $extension = match ($contentType) {
                        'image/jpeg'      => 'jpg',
                        'image/png'       => 'png',
                        'application/pdf' => 'pdf',
                        'video/mp4'       => 'mp4',
                        default           => 'bin',
                    };
                    $fileName .= '.'.$extension;
                }

                $tempPath = $this->downloadToTempFile($url, $maxBytes);

                if ($tempPath === null) {
                    $errors[] = $sizeMessage.': '.$url;

                    continue;
                }

                if ($tempPath === false) {
                    $errors[] = "Failed to download: $url";

                    continue;
                }

                $files[] = new UploadedFile(
                    $tempPath,
                    $fileName,
                    mime_content_type($tempPath) ?: null,
                    UPLOAD_ERR_OK,
                    true
                );
            } catch (\Exception $e) {
                $errors[] = $e->getMessage();
            }
        }

        if (! empty($errors)) {
            $this->deleteTempFiles($files);

            return response()->json([
                'success'         => false,
                'message'         => trans('dam::app.admin.dam.asset.datagrid.file-process-failed'),
                'errors'          => $errors,
                'files_processed' => count($files),
            ], 422);
        }

        return $files;
    }

    /**
     * Download a remote file into a temp file, refusing anything above $maxBytes.
     * The curl handler is kept (no "stream" option) so the SafeWebhookUrl DNS pin
     * stays in force. Returns the temp path, null when the file is too large, or
     * false when the download failed or was empty. No temp file is left on failure.
     */
    protected function downloadToTempFile(string $url, int $maxBytes): string|false|null
    {
        $tempPath = tempnam(sys_get_temp_dir(), 'dam_api_url_');
        $tooLarge = false;

        $guard = function (int $size) use ($maxBytes, &$tooLarge): void {
            if ($size > $maxBytes) {
                $tooLarge = true;

                throw new MediaTooLargeException('Media file exceeds the maximum allowed size.');
            }
        };

        try {
            $response = Http::sink($tempPath)->withOptions(SafeWebhookUrl::httpOptions($url) + [
                'on_headers' => fn (ResponseInterface $headers) => $guard((int) $headers->getHeaderLine('Content-Length')),
                'progress'   => fn (int $expected, int $downloaded) => $guard(max($expected, $downloaded)),
            ])->get($url);
        } catch (\Throwable $e) {
            @unlink($tempPath);

            if ($tooLarge) {
                return null;
            }

            throw $e;
        }

        clearstatcache(true, $tempPath);
        $size = file_exists($tempPath) ? (int) filesize($tempPath) : 0;

        if ($size > $maxBytes || (int) $response->header('Content-Length') > $maxBytes) {
            @unlink($tempPath);

            return null;
        }

        if ($response->failed() || $size === 0) {
            @unlink($tempPath);

            return false;
        }

        return $tempPath;
    }

    /**
     * Largest remote file the API upload by URL accepts, in bytes; the same
     * limit as a normal file upload.
     */
    protected function remoteDownloadMaxBytes(): int
    {
        $maxKb = AssetHelper::getMaxUploadSizeKb();

        return $maxKb >= intdiv(PHP_INT_MAX, 1024) ? PHP_INT_MAX : $maxKb * 1024;
    }

    /**
     * @param  array<int, UploadedFile>  $files
     */
    protected function deleteTempFiles(array $files): void
    {
        foreach ($files as $file) {
            @unlink($file->getPathname());
        }
    }

    private function isSafeRemoteUrl(string $url): bool
    {
        return SafeWebhookUrl::validate($url)['valid'] ?? false;
    }

    public function upload(Request $request): JsonResponse
    {
        set_time_limit(0);
        ignore_user_abort(true);

        $request->validate([
            'directory_id' => 'required|exists:dam_directories,id',
        ]);

        $maxKb = AssetHelper::getMaxUploadSizeKb();
        $sizeMessage = trans('dam::app.admin.dam.asset.datagrid.file-too-large', [
            'size' => $this->humanReadableSize($maxKb),
        ]);

        $files = [];

        if ($request->has('files') && ! $request->hasFile('files')) {
            $files = $this->downloadAndConvertFiles($request);
            if ($files instanceof JsonResponse) {
                return $files;
            }

            try {
                return $this->storeUploadedFiles($request, $files);
            } finally {
                $this->deleteTempFiles($files);
            }
        } else {
            $request->validate([
                'files'   => 'required|array',
                'files.*' => 'file|max:'.$maxKb,
            ], [
                'files.*.max'      => $sizeMessage,
                'files.*.uploaded' => $sizeMessage,
                'files.*.file'     => $sizeMessage,
            ]);
            $files = $request->file('files');
        }

        return $this->storeUploadedFiles($request, $files);
    }

    /**
     * @param  array<int, mixed>  $files
     */
    protected function storeUploadedFiles(Request $request, array $files): JsonResponse
    {
        $directoryId = $request->get('directory_id');

        $service = app(DirectoryPermissionService::class);
        if (! $service->canAccess((int) $directoryId)) {
            return response()->json([
                'success' => false,
                'message' => trans('dam::app.admin.permissions.unauthorized'),
            ], 403);
        }

        $directory = $this->directoryRepository->find($directoryId);
        $directoryPath = sprintf('%s/%s', Directory::ASSETS_DIRECTORY, $directory->generatePath());
        $disk = Directory::getAssetDisk();

        $uploadFiles = [];
        $assetIds = [];
        $errors = [];

        foreach ($files as $file) {
            if (! ($file instanceof UploadedFile)) {
                $errors[] = trans('dam::app.admin.dam.asset.datagrid.invalid-file');

                continue;
            }

            $extension = strtolower($file->getClientOriginalExtension());
            $mimeType = $file->getMimeType();

            if (AssetHelper::isForbiddenFile($extension, $mimeType, $file->getClientOriginalName(), $file->getRealPath())) {
                $errors[] = trans('dam::app.admin.dam.asset.datagrid.file-forbidden-type').': '.$file->getClientOriginalName();

                continue;
            }

            if (! $directory->isWritable($directoryPath)) {
                $errors[] = trans('dam::app.admin.dam.index.directory.not-writable', [
                    'actionType' => 'write',
                    'type'       => 'directory',
                    'path'       => $directoryPath,
                ]);
                break;
            }

            try {
                $originalName = $file->getClientOriginalName();
                $uniqueFileName = $this->generateUniqueFileName($directoryPath, $originalName);

                $filePath = $this->fileStorer->store(
                    path: $directoryPath,
                    file: $file,
                    fileName: $uniqueFileName,
                    options: [FileStorer::HASHED_FOLDER_NAME_KEY => false, 'disk' => $disk]
                );

                $localFilePath = $file->getRealPath();
                $metaData = $this->metadataExtractionService->extractMetadata($localFilePath, disk: 'local', originalFileName: $originalName);

                $asset = Asset::create([
                    'file_name' => $uniqueFileName,
                    'file_type' => AssetHelper::getFileType($file),
                    'file_size' => $file->getSize(),
                    'mime_type' => $mimeType,
                    'extension' => $extension,
                    'path'      => $filePath,
                    'meta_data' => json_encode($metaData),
                ]);

                $this->attachAudioCoverArt($asset, $localFilePath, $mimeType, $metaData, $disk);

                if ($asset->file_type === 'video') {
                    GenerateVideoThumbnail::dispatch($asset->id)->afterCommit();
                } elseif (strtolower((string) $asset->extension) === 'pdf') {
                    GeneratePdfThumbnail::dispatch($asset->id)->afterCommit();
                }

                $assetIds[] = $asset->id;
                $uploadFiles[] = $asset;
            } catch (\Exception $e) {
                $errors[] = trans('dam::app.admin.dam.asset.datagrid.file-upload-failed').': '.$file->getClientOriginalName().' : '.$e->getMessage();
            }
        }

        if ($request->has('directory_id')) {
            $this->mappedWithDirectory($assetIds, $request->get('directory_id'));
        }

        if ($uploadFiles && $this->autoTagEligible() && $this->autoTaggingService->isEnabled()) {
            resolve(AiTaggingDispatcher::class)->dispatch(collect($uploadFiles), auth()->guard('api')->id());
        }

        $response = [
            'success' => count($errors) === 0,
            'files'   => $uploadFiles,
            'message' => count($uploadFiles) > 1
                ? trans('dam::app.admin.dam.asset.datagrid.files-upload-success')
                : trans('dam::app.admin.dam.asset.datagrid.file-upload-success'),
        ];

        if (! empty($errors)) {
            $response['errors'] = $errors;
            $response['message'] = count($errors) === 1
                ? $errors[0]
                : trans('dam::app.admin.dam.asset.datagrid.files-upload-failed');
        }

        return response()->json($response, count($errors) === 0 ? 201 : 422);
    }

    public function reUpload(Request $request)
    {
        set_time_limit(0);
        ignore_user_abort(true);

        $maxKb = AssetHelper::getMaxUploadSizeKb();
        $sizeMessage = trans('dam::app.admin.dam.asset.datagrid.file-too-large', [
            'size' => $this->humanReadableSize($maxKb),
        ]);

        $request->validate([
            'file'     => 'required|file|max:'.$maxKb,
            'asset_id' => 'required|exists:dam_assets,id',
        ], [
            'file.max'      => $sizeMessage,
            'file.uploaded' => $sizeMessage,
            'file.file'     => $sizeMessage,
        ]);

        $file = $request->file('file');
        $assetId = $request->get('asset_id');
        $asset = $this->assetRepository->find($assetId);
        if (! $asset) {
            return response()->json([
                'success' => false,
                'message' => trans('dam::app.admin.dam.asset.datagrid.not-found'),
            ], 404);
        }

        $this->damAuthorizeAsset($assetId);

        $directoryId = $asset->directories()->first()->id ?? null;
        $directory = $this->directoryRepository->find($directoryId);
        $directoryPath = sprintf('%s/%s', Directory::ASSETS_DIRECTORY, $directory->generatePath());

        if (! $directory->isWritable($directoryPath)) {
            return response()->json([
                'success' => false,
                'message' => trans('dam::app.admin.dam.index.directory.not-writable', [
                    'type'       => 'file',
                    'actionType' => 'create',
                    'path'       => $directoryPath,
                ]),
            ], 403);
        }

        if ($file instanceof UploadedFile) {
            $extension = strtolower($file->getClientOriginalExtension());
            $mimeType = $file->getMimeType();

            if (AssetHelper::isForbiddenFile($extension, $mimeType, $file->getClientOriginalName(), $file->getRealPath())) {
                return response()->json([
                    'success' => false,
                    'message' => trans('dam::app.admin.dam.index.directory.not-allowed'),
                ], 400);
            }

            $disk = Directory::getAssetDisk();
            Storage::disk($disk)->delete($asset->path);
            $originalName = $file->getClientOriginalName();
            $uniqueFileName = $this->generateUniqueFileName($directoryPath, $originalName);

            $localFilePath = $file->getRealPath();
            $metaData = $this->metadataExtractionService->extractMetadata($localFilePath, disk: 'local', originalFileName: $originalName);

            if (str_starts_with($mimeType ?? '', 'audio/') && $localFilePath && file_exists($localFilePath)) {
                $coverData = $this->metadataExtractionService->extractCoverArtData($localFilePath);
                if ($coverData) {
                    $coverPath = $this->metadataExtractionService->storeCoverArt($coverData, $asset->id, $disk);
                    if ($coverPath) {
                        $metaData = array_merge($metaData, ['cover_art_path' => $coverPath]);
                    }
                }
            }

            $filePath = $this->fileStorer->store(
                path: $directoryPath,
                file: $file,
                fileName: $uniqueFileName,
                options: [FileStorer::HASHED_FOLDER_NAME_KEY => false, 'disk' => $disk]
            );

            $asset->update([
                'file_name' => $uniqueFileName,
                'file_type' => AssetHelper::getFileType($file),
                'file_size' => $file->getSize(),
                'mime_type' => $file->getMimeType(),
                'extension' => $file->getClientOriginalExtension(),
                'path'      => $filePath,
                'meta_data' => $metaData,
            ]);

            if ($asset->file_type === 'image' && $this->autoTagEligible() && $this->autoTaggingService->isEnabled()) {
                TagAssetWithAi::dispatch($asset->id, $disk, userId: auth()->guard('api')->id())->afterCommit();
            }
        }

        return response()->json([
            'success' => true,
            'message' => trans('dam::app.admin.dam.asset.edit.file-re-upload-success'),
            'file'    => $asset,
        ], 201);
    }

    private function attachAudioCoverArt(Asset $asset, ?string $localFilePath, ?string $mimeType, array $metaData, string $disk): void
    {
        if (! str_starts_with($mimeType ?? '', 'audio/')) {
            return;
        }

        if (! $localFilePath || ! file_exists($localFilePath)) {
            return;
        }

        $coverData = $this->metadataExtractionService->extractCoverArtData($localFilePath);
        if (! $coverData) {
            return;
        }

        $coverPath = $this->metadataExtractionService->storeCoverArt($coverData, $asset->id, $disk);
        if (! $coverPath) {
            return;
        }

        $asset->update(['meta_data' => array_merge($metaData, ['cover_art_path' => $coverPath])]);
    }

    /**
     * API keys authenticate on the 'api' guard, so the key's scopes are checked instead of the admin ACL.
     */
    protected function autoTagEligible(): bool
    {
        $user = auth()->guard('api')->user();
        $apiKey = $user?->apiKey;

        if (! $apiKey || $apiKey->revoked || ! $user->status) {
            return false;
        }

        if ($apiKey->permission_type === 'all') {
            return true;
        }

        return $apiKey->hasPermission('api.dam.assets.update') && $apiKey->hasPermission('api.dam.tags.create');
    }

    protected function humanReadableSize(int $kilobytes): string
    {
        if ($kilobytes >= 1024 * 1024) {
            return round($kilobytes / 1024 / 1024, 2).' GB';
        }

        if ($kilobytes >= 1024) {
            return round($kilobytes / 1024, 2).' MB';
        }

        return $kilobytes.' KB';
    }

    public function show(int $id): JsonResponse
    {
        $asset = $this->assetRepository->find($id);
        $disk = Directory::getAssetDisk();

        if (! $asset) {
            return response()->json([
                'success' => false,
                'message' => trans('dam::app.admin.dam.asset.datagrid.not-found'),
            ], 404);
        }

        $this->damAuthorizeAsset($id);

        $asset->previewPath = AssetHelper::getPreviewUrl(
            $asset->path,
            $asset->file_size
        );

        if ($asset->file_type === 'image') {
            $metaData = $this->getMetadata($asset->path, $disk);

            if ($metaData['success']) {
                if (isset($metaData['data']['UndefinedTag:0xEA1C'])) {
                    unset($metaData['data']['UndefinedTag:0xEA1C']);
                }

                $asset->embeddedMetaInfo = $metaData['data'] ?? [];
            }
        }

        $asset->resources = $asset->resources()->get();

        $asset->comments = $asset->comments()->orderBy('created_at', 'desc')->get();

        $tags = $this->assetTagRepository->getTagsByAssetId($id);

        $properties = $this->assetPropertyRepository->where('dam_asset_id', $id)->get();

        return response()->json([
            'success' => true,
            'message' => trans('dam::app.admin.dam.asset.datagrid.show-success'),
            'data'    => [
                'asset'    => $asset,
                'tags'     => $tags,
                'property' => $properties,
            ],
        ], 200);
    }

    /**
     * Includes whether AI tagging is still queued, so API clients know when to stop polling.
     */
    public function tags(int $id): JsonResponse
    {
        $asset = $this->assetRepository->find($id);

        if (! $asset) {
            return response()->json([
                'success' => false,
                'message' => trans('dam::app.admin.dam.asset.datagrid.not-found'),
            ], 404);
        }

        $this->damAuthorizeAsset($id);

        return response()->json([
            'success'            => true,
            'ai_tagging_pending' => $this->autoTaggingService->isPending($asset),
            'data'               => $asset->tags()
                ->orderBy('name')
                ->get(['dam_tags.id', 'dam_tags.name'])
                ->map(fn (Tag $tag): array => ['id' => $tag->id, 'name' => $tag->name])
                ->values(),
        ]);
    }

    public function metadata(int $id): JsonResponse
    {
        $asset = $this->assetRepository->find($id);

        if (! $asset) {
            return response()->json([
                'success' => false,
                'message' => trans('dam::app.admin.dam.asset.datagrid.not-found'),
            ], 404);
        }

        $this->damAuthorizeAsset($id);

        $metaData = $asset->meta_data ?? [];

        if (is_string($metaData)) {
            $decoded = json_decode($metaData, true);
            $metaData = is_array($decoded) ? $decoded : [];
        }

        if (empty($metaData) && $asset->file_type === 'image') {
            $result = $this->getMetadata($asset->path, Directory::getAssetDisk());

            if (! empty($result['success'])) {
                if (isset($result['data']['UndefinedTag:0xEA1C'])) {
                    unset($result['data']['UndefinedTag:0xEA1C']);
                }

                $metaData = $result['data'] ?? [];
            }
        }

        return response()->json([
            'success' => true,
            'message' => trans('dam::app.admin.dam.asset.datagrid.show-success'),
            'data'    => [
                'asset_id'  => $asset->id,
                'file_name' => $asset->file_name,
                'file_type' => $asset->file_type,
                'mime_type' => $asset->mime_type,
                'meta_data' => $metaData,
            ],
        ], 200);
    }

    public function edit(int $id): JsonResponse
    {
        $asset = $this->assetRepository->find($id);
        $disk = Directory::getAssetDisk();

        if (! $asset) {
            return response()->json([
                'success' => false,
                'message' => trans('dam::app.admin.dam.asset.datagrid.not-found'),
            ], 404);
        }

        $this->damAuthorizeAsset($id);

        $asset->previewPath = AssetHelper::getPreviewUrl(
            $asset->path,
            1356
        );

        if ($asset->file_type === 'image') {
            $metaData = $this->getMetadata($asset->path, $disk);

            if ($metaData['success']) {

                if (isset($metaData['data']['UndefinedTag:0xEA1C'])) {
                    unset($metaData['data']['UndefinedTag:0xEA1C']);
                }

                $asset->embeddedMetaInfo = $metaData['data'] ?? [];
            }
        }

        $asset->comments = $asset->comments()->orderBy('created_at', 'desc')->get();

        $tags = $this->assetTagRepository->all();

        return response()->json([
            'success' => true,
            'message' => trans('dam::app.admin.dam.asset.datagrid.edit-success'),
            'data'    => [
                'asset'    => $asset,
                'comments' => $asset->comments,
                'tags'     => $tags,
            ],
        ], 200);
    }

    public function update(Request $request, $id): JsonResponse
    {
        $asset = Asset::find($id);

        if (! $asset) {
            return response()->json([
                'success' => false,
                'message' => trans('dam::app.admin.dam.asset.datagrid.not-found-to-update'),
            ], 404);
        }

        $this->damAuthorizeAsset((int) $id);

        $request->validate([
            'file_name' => ['sometimes', 'string', 'max:255', 'regex:/^(?!\.)[\w .-]+$/'],
            'tags'      => 'array',
        ]);

        $asset->update($request->only(['file_name']));

        if ($request->has('tags')) {
            $invalidTags = array_diff($request->input('tags'), Tag::pluck('id')->toArray());

            if (! empty($invalidTags)) {
                return response()->json([
                    'success' => false,
                    'message' => trans('dam::app.admin.dam.asset.tags.not-found'),
                ], 400);
            }

            $asset->tags()->sync($request->input('tags'));

            DashboardStats::invalidate();
        }

        return response()->json([
            'success' => true,
            'data'    => $asset,
            'message' => trans('dam::app.admin.dam.asset.datagrid.update-success'),
        ]);
    }

    public function destroy($id): JsonResponse
    {
        $asset = Asset::find($id);

        if (! $asset) {
            return response()->json([
                'success' => false,
                'message' => trans('dam::app.admin.dam.asset.datagrid.not-found-to-destroy'),
            ], 404);
        }

        $this->damAuthorizeAsset((int) $id);

        if ($asset->resources()->exists()) {
            return response()->json([
                'success' => false,
                'message' => trans('dam::app.admin.dam.asset.delete-failed-due-to-attached-resources', ['assets' => $asset->file_name]),
            ], 409);
        }

        $disk = Directory::getAssetDisk();
        $fileDeleted = Storage::disk($disk)->delete($asset->path);

        if (! $fileDeleted) {
            return new JsonResponse([
                'message' => trans('dam::app.admin.dam.index.directory.not-writable', [
                    'type'       => 'file',
                    'actionType' => 'delete',
                    'path'       => $asset->path,
                ]),
            ], 500);
        }

        $asset->delete();

        return response()->json([
            'success' => true,
            'message' => trans('dam::app.admin.dam.asset.delete-success'),
        ]);
    }

    public function signedUrl(int $id)
    {
        $asset = Asset::find($id);
        $disk = Directory::getAssetDisk();

        if (! $asset || ! Storage::disk($disk)->exists($asset->path)) {
            abort(404);
        }

        return Storage::disk($disk)->download(
            $asset->path,
            $asset->file_name ?? basename($asset->path)
        );
    }

    public function download(int $id)
    {
        $this->damAuthorizeAsset($id);

        $asset = Asset::find($id);
        $disk = Directory::getAssetDisk();

        if (! $asset || ! Storage::disk($disk)->exists($asset->path)) {
            return response()->json([
                'success' => false,
                'message' => trans('dam::app.admin.dam.asset.datagrid.not-found-or-no-file'),
            ], 404);
        }

        $fileName = $asset->file_name ?? basename($asset->path);

        if (config('filesystems.default') === 's3') {
            $downloadUrl = Storage::disk($disk)->temporaryUrl(
                $asset->path,
                now()->addMinutes(10),
                [
                    'ResponseContentDisposition' => 'attachment; filename="'.$fileName.'"',
                ]
            );
        } else {
            $downloadUrl = URL::temporarySignedRoute(
                'admin.api.dam.assets.private.download',
                now()->addMinutes(10),
                ['id' => $asset->id]
            );
        }

        return response()->json([
            'success' => true,
            'message' => trans('dam::app.admin.dam.asset.datagrid.download-link-ready'),
            'data'    => [
                'download_url' => $downloadUrl,
            ],
        ], 200);
    }
}

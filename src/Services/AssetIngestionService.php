<?php

namespace Webkul\DAM\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Webkul\DAM\Exceptions\DirectoryAccessDeniedException;
use Webkul\DAM\Exceptions\ForbiddenMediaException;
use Webkul\DAM\Exceptions\MediaTooLargeException;
use Webkul\DAM\Filesystem\FileStorer;
use Webkul\DAM\Helpers\AssetHelper;
use Webkul\DAM\Jobs\ProcessAssetUpload;
use Webkul\DAM\Models\Asset;
use Webkul\DAM\Models\Directory;
use Webkul\DAM\Models\UploadBatch;
use Webkul\DAM\Models\UploadTracker;

class AssetIngestionService
{
    protected const OVERWRITE_BACKUP_DIRECTORY = '.dam-overwrite-backups';

    /**
     * The file an overwrite replaced in the row being ingested, kept until the
     * row commits so a failed row can put it back.
     *
     * @var array{path: string, backup: ?string, stored: ?string, disk: string}|null
     */
    protected ?array $pendingOverwrite = null;

    public function __construct(
        protected AssetPathResolver $pathResolver,
        protected FileStorer $fileStorer,
        protected DirectoryPermissionService $permissionService,
    ) {}

    /**
     * @param  array<int, string>  $extraDirectoryNames
     */
    public function ingest(
        string $localPath,
        string $damPath,
        ?string $fileName,
        string $conflictStrategy,
        bool $autoTag,
        array $extraDirectoryNames = [],
        ?UploadTracker $tracker = null,
    ): IngestResult {
        $this->pendingOverwrite = null;

        $this->pathResolver->resetCreatedStoragePaths();

        $disk = Directory::getAssetDisk();

        $destinationPath = $this->pathResolver->destinationPath($damPath, $fileName);

        $existing = Asset::where('path', $destinationPath)->first();

        if ($existing && $conflictStrategy === 'skip') {
            return new IngestResult('skipped', $existing);
        }

        $directoryId = $this->pathResolver->resolveDirectoryForPath($damPath);

        $this->assertDirectoryWritable($directoryId);

        if ($existing && $conflictStrategy === 'update_metadata') {
            $this->mapDirectories($existing, $directoryId, $extraDirectoryNames);

            return new IngestResult('updated', $existing);
        }

        $file = $this->makeUploadedFile($localPath, basename($destinationPath));

        $this->guardFile($file, $localPath);

        $storedPath = null;

        try {
            if ($existing && $conflictStrategy === 'overwrite') {
                $this->backUpOverwrittenFile($existing->path, $disk);
            }

            $storedPath = $this->fileStorer->store(
                path: dirname($destinationPath),
                file: $file,
                fileName: basename($destinationPath),
                options: [FileStorer::HASHED_FOLDER_NAME_KEY => false, 'disk' => $disk],
            );

            if ($this->pendingOverwrite !== null) {
                $this->pendingOverwrite['stored'] = $storedPath;
            }

            $payload = [
                'file_name' => basename($destinationPath),
                'file_type' => AssetHelper::getFileType($file),
                'file_size' => $file->getSize(),
                'mime_type' => $file->getMimeType(),
                'extension' => $file->getClientOriginalExtension(),
                'path'      => $storedPath,
            ];

            if ($existing) {
                $existing->update($payload);
                $asset = $existing;
                $status = 'updated';
            } else {
                $asset = Asset::create($payload);
                $status = 'created';
            }

            $this->mapDirectories($asset, $directoryId, $extraDirectoryNames);
        } catch (\Throwable $e) {
            if (! $existing && $storedPath !== null) {
                $this->discardStoredFile($storedPath);
            }

            $this->restoreOverwrittenFile();

            throw $e;
        }

        $this->finishOverwriteAfterCommit($disk);

        $batchId = $tracker ? $this->addToTracker($tracker, $asset) : null;

        ProcessAssetUpload::dispatch($asset->id, $batchId, $autoTag, userId: auth()->id())->afterCommit();

        return new IngestResult($status, $asset);
    }

    /**
     * Files sharing a tracker share one AI tagging Job Tracker entry.
     */
    protected function addToTracker(UploadTracker $tracker, Asset $asset): int
    {
        $batch = UploadBatch::create([
            'upload_tracker_id' => $tracker->id,
            'asset_id'          => $asset->id,
            'state'             => UploadBatch::STATE_PENDING,
        ]);

        UploadTracker::whereKey($tracker->id)->increment('total_files');

        return $batch->id;
    }

    /**
     * Remove a file this service stored, with its derivatives, after the row
     * that created it failed.
     */
    public function discardStoredFile(string $path): void
    {
        $disk = Directory::getAssetDisk();

        Storage::disk($disk)->delete($path);
        AssetHelper::clearDerivatives($path, $disk);
    }

    /**
     * Forget the directory ids resolved so far, after a rolled-back row may
     * have removed directories that were created inside its transaction, and
     * remove the still-empty storage folders that row created.
     */
    public function forgetResolvedDirectories(): void
    {
        $disk = Directory::getAssetDisk();
        $storage = Storage::disk($disk);

        foreach (array_reverse($this->pathResolver->pullCreatedStoragePaths()) as $path) {
            $directory = Directory::ASSETS_DIRECTORY.'/'.$path;

            if ($storage->exists($directory) && $storage->allFiles($directory) === []) {
                $storage->deleteDirectory($directory);
            }
        }

        $this->pathResolver->forget();
    }

    /**
     * Undo the file side of a failed overwrite: drop the newly stored file and
     * move the replaced file back. A no-op when the row overwrote nothing.
     */
    public function restoreOverwrittenFile(): void
    {
        $pending = $this->pendingOverwrite;

        $this->pendingOverwrite = null;

        if ($pending === null) {
            return;
        }

        $storage = Storage::disk($pending['disk']);

        if ($pending['stored'] !== null) {
            $storage->delete($pending['stored']);
        }

        if ($pending['backup'] !== null && $storage->exists($pending['backup'])) {
            $storage->delete($pending['path']);
            $storage->move($pending['backup'], $pending['path']);
            $storage->deleteDirectory(dirname($pending['backup']));
        }
    }

    /**
     * Move the file about to be overwritten aside, so it can be restored when
     * the row fails before it commits.
     */
    protected function backUpOverwrittenFile(string $path, string $disk): void
    {
        $storage = Storage::disk($disk);

        $backup = null;

        if ($storage->exists($path)) {
            $backup = self::OVERWRITE_BACKUP_DIRECTORY.'/'.Str::uuid()->toString().'/'.basename($path);

            $storage->move($path, $backup);
        }

        $this->pendingOverwrite = ['path' => $path, 'backup' => $backup, 'stored' => null, 'disk' => $disk];
    }

    /**
     * Once the row commits, delete the backup and the replaced file's
     * derivatives. Registered before the upload job, so it runs first.
     */
    protected function finishOverwriteAfterCommit(string $disk): void
    {
        $pending = $this->pendingOverwrite;

        if ($pending === null) {
            return;
        }

        DB::afterCommit(function () use ($pending, $disk): void {
            if ($this->pendingOverwrite === $pending) {
                $this->pendingOverwrite = null;
            }

            $storage = Storage::disk($disk);

            if ($pending['backup'] !== null) {
                $storage->deleteDirectory(dirname($pending['backup']));
            }

            AssetHelper::clearDerivatives($pending['path'], $disk);
        });
    }

    protected function makeUploadedFile(string $localPath, string $originalName): UploadedFile
    {
        return new UploadedFile($localPath, $originalName, null, null, true);
    }

    protected function guardFile(UploadedFile $file, string $localPath): void
    {
        $maxBytes = AssetHelper::getMaxUploadSizeKb() * 1024;

        if (filesize($localPath) > $maxBytes) {
            throw new MediaTooLargeException('Media file exceeds the maximum allowed size.');
        }

        $extension = strtolower($file->getClientOriginalExtension());

        if (AssetHelper::isForbiddenFile($extension, $file->getMimeType(), $file->getClientOriginalName(), $localPath)) {
            throw new ForbiddenMediaException('Media file type is not allowed.');
        }
    }

    /**
     * @param  array<int, string>  $extraDirectoryPaths
     */
    protected function mapDirectories(Asset $asset, int $directoryId, array $extraDirectoryPaths): void
    {
        $ids = [$directoryId];

        foreach ($extraDirectoryPaths as $path) {
            $path = trim((string) $path);

            if ($path === '') {
                continue;
            }

            try {
                $extraId = $this->pathResolver->resolveDirectory($path);

                $this->assertDirectoryWritable($extraId);

                $ids[] = $extraId;
            } catch (DirectoryAccessDeniedException) {
                continue;
            }
        }

        $asset->directories()->syncWithoutDetaching(array_unique($ids));
    }

    protected function assertDirectoryWritable(int $directoryId): void
    {
        if ($this->permissionService->bypass()) {
            return;
        }

        if ($this->pathResolver->wasCreated($directoryId)) {
            return;
        }

        if (! $this->permissionService->canAccess($directoryId)) {
            throw new DirectoryAccessDeniedException('No permission to write into directory id '.$directoryId);
        }
    }
}

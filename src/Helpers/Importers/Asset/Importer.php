<?php

namespace Webkul\DAM\Helpers\Importers\Asset;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Ramsey\Uuid\Uuid;
use Webkul\DAM\Exceptions\BlockedMediaHostException;
use Webkul\DAM\Exceptions\DirectoryAccessDeniedException;
use Webkul\DAM\Exceptions\ForbiddenMediaException;
use Webkul\DAM\Exceptions\InvalidMediaUrlException;
use Webkul\DAM\Exceptions\InvalidPathException;
use Webkul\DAM\Exceptions\MediaTooLargeException;
use Webkul\DAM\Exceptions\UnreachableMediaException;
use Webkul\DAM\Helpers\AssetHelper;
use Webkul\DAM\Models\Asset;
use Webkul\DAM\Models\AssetProperty;
use Webkul\DAM\Models\Directory;
use Webkul\DAM\Models\UploadBatch;
use Webkul\DAM\Models\UploadTracker;
use Webkul\DAM\Repositories\AssetPropertyRepository;
use Webkul\DAM\Repositories\AssetRepository;
use Webkul\DAM\Repositories\AssetTagRepository;
use Webkul\DAM\Services\AssetAutoTaggingService;
use Webkul\DAM\Services\AssetIngestionService;
use Webkul\DAM\Services\AssetPathResolver;
use Webkul\DAM\Services\DirectoryPermissionService;
use Webkul\DAM\Services\IngestResult;
use Webkul\DAM\Services\RemoteMediaDownloader;
use Webkul\DAM\Traits\SettlesUploadBatch;
use Webkul\DataTransfer\Contracts\JobTrackBatch as JobTrackBatchContract;
use Webkul\DataTransfer\Helpers\Import;
use Webkul\DataTransfer\Helpers\Importers\AbstractImporter;
use Webkul\DataTransfer\Models\JobTrackProxy;
use Webkul\DataTransfer\Repositories\JobTrackBatchRepository;
use Webkul\DataTransfer\Services\JobLogger;

class Importer extends AbstractImporter
{
    use SettlesUploadBatch;

    public const ENTITY_TYPE = 'assets';

    public const ERROR_PATH_NOT_FOUND = 'asset_path_not_found';

    public const ERROR_ASSET_NOT_FOUND = 'asset_not_found';

    public const ERROR_ASSET_EXISTS = 'asset_already_exists';

    public const ERROR_DIRECTORY_REQUIRED = 'directory_required';

    public const ERROR_DIRECTORY_FORBIDDEN = 'directory_forbidden';

    public const ERROR_ASSET_HAS_RESOURCES = 'asset_has_resources';

    public const ERROR_MEDIA_SOURCE_NOT_FOUND = 'media_source_not_found';

    public const ERROR_URL_INVALID = 'url_invalid';

    public const ERROR_URL_UNREACHABLE = 'url_unreachable';

    public const ERROR_URL_BLOCKED = 'url_blocked';

    public const ERROR_FILE_TOO_LARGE = 'file_too_large';

    public const ERROR_FORBIDDEN_FILE = 'forbidden_file';

    public const ERROR_IMPORT_FAILED = 'import_failed';

    public const ERROR_PROPERTIES_INVALID = 'properties_invalid';

    /**
     * Key under which a batch row carries its row number in the source file.
     */
    protected const ROW_NUMBER_KEY = '_row_number';

    protected int $validatingRowNumber = 0;

    /**
     * Errors raised by the batch being imported: message => row numbers.
     *
     * @var array<string, list<int>>
     */
    protected array $batchErrors = [];

    protected ?string $defaultPropertyLocale = null;

    protected ?UploadTracker $taggingTracker = null;

    protected array $validColumnNames = [
        'path',
        'directory',
        'file_name',
        'tags',
        'properties',
        'file_type',
        'file_size',
        'mime_type',
        'extension',
    ];

    protected array $permanentAttributes = [
        'path',
    ];

    protected array $messages = [
        self::ERROR_PATH_NOT_FOUND          => 'dam::app.data-transfer.importers.assets.validation.errors.path-not-found',
        self::ERROR_ASSET_NOT_FOUND         => 'dam::app.data-transfer.importers.assets.validation.errors.asset-not-found',
        self::ERROR_ASSET_EXISTS            => 'dam::app.data-transfer.importers.assets.validation.errors.asset-already-exists',
        self::ERROR_DIRECTORY_REQUIRED      => 'dam::app.data-transfer.importers.assets.validation.errors.directory-required',
        self::ERROR_DIRECTORY_FORBIDDEN     => 'dam::app.data-transfer.importers.assets.validation.errors.directory-forbidden',
        self::ERROR_ASSET_HAS_RESOURCES     => 'dam::app.data-transfer.importers.assets.validation.errors.asset-has-resources',
        self::ERROR_MEDIA_SOURCE_NOT_FOUND  => 'dam::app.data-transfer.importers.assets.validation.errors.media-source-not-found',
        self::ERROR_URL_INVALID             => 'dam::app.data-transfer.importers.assets.validation.errors.url-invalid',
        self::ERROR_URL_UNREACHABLE         => 'dam::app.data-transfer.importers.assets.validation.errors.url-unreachable',
        self::ERROR_URL_BLOCKED             => 'dam::app.data-transfer.importers.assets.validation.errors.url-blocked',
        self::ERROR_FILE_TOO_LARGE          => 'dam::app.data-transfer.importers.assets.validation.errors.file-too-large',
        self::ERROR_FORBIDDEN_FILE          => 'dam::app.data-transfer.importers.assets.validation.errors.forbidden-file',
        self::ERROR_IMPORT_FAILED           => 'dam::app.data-transfer.importers.assets.validation.errors.import-failed',
        self::ERROR_PROPERTIES_INVALID      => 'dam::app.data-transfer.importers.assets.validation.errors.properties-invalid',
    ];

    public function __construct(
        protected JobTrackBatchRepository $importBatchRepository,
        protected AssetRepository $assetRepository,
        protected AssetTagRepository $assetTagRepository,
        protected AssetPropertyRepository $assetPropertyRepository,
        protected AssetPathResolver $pathResolver,
        protected AssetIngestionService $ingestionService,
        protected RemoteMediaDownloader $remoteMediaDownloader,
        protected DirectoryPermissionService $permissionService,
    ) {
        parent::__construct($importBatchRepository);
    }

    protected function initErrorMessages(): void
    {
        foreach ($this->messages as $errorCode => $message) {
            $this->errorHelper->addErrorMessage($errorCode, trans($message));
        }

        parent::initErrorMessages();
    }

    public function validateRow(array $rowData, int $rowNumber): bool
    {
        $this->validatingRowNumber = $rowNumber;

        if (isset($this->validatedRows[$rowNumber])) {
            return ! $this->errorHelper->isRowInvalid($rowNumber);
        }

        $this->validatedRows[$rowNumber] = true;

        $validator = Validator::make($rowData, [
            'path' => ['required', 'string'],
        ]);

        if ($validator->fails()) {
            $this->skipRow($rowNumber, self::ERROR_PATH_NOT_FOUND, 'path', trans($this->messages[self::ERROR_PATH_NOT_FOUND]));

            return false;
        }

        if ($this->import->action !== Import::ACTION_DELETE && trim((string) ($rowData['directory'] ?? '')) === '') {
            $this->skipRow($rowNumber, self::ERROR_DIRECTORY_REQUIRED, 'directory', trans($this->messages[self::ERROR_DIRECTORY_REQUIRED]));

            return false;
        }

        if ($this->import->action !== Import::ACTION_DELETE && $this->rejectInvalidProperties($rowData, $rowNumber)) {
            return false;
        }

        if ($this->import->action !== Import::ACTION_DELETE && $this->rejectUnusableServerFile($rowData, $rowNumber)) {
            return false;
        }

        return ! $this->errorHelper->isRowInvalid($rowNumber);
    }

    /**
     * Checks a row's images-directory file while validating, so an unusable file counts towards the
     * job's error limit before anything is imported. A row that skips or updates an existing asset
     * needs no file; remote links are only fetched while importing.
     */
    protected function rejectUnusableServerFile(array $rowData, int $rowNumber): bool
    {
        $source = trim((string) $rowData['path']);

        if ($this->isHttpUrl($source)) {
            return false;
        }

        $fileName = trim((string) ($rowData['file_name'] ?? '')) ?: $this->leafName($source);

        $localPath = $this->hasParentSegment($source)
            ? null
            : $this->resolveServerFile((string) ($this->import->images_directory_path ?? ''), $source, $fileName);

        if ($localPath === null) {
            if ($this->reusesExistingAsset($rowData, $fileName)) {
                return false;
            }

            $this->skipRow($rowNumber, self::ERROR_MEDIA_SOURCE_NOT_FOUND, 'path', trans($this->messages[self::ERROR_MEDIA_SOURCE_NOT_FOUND]));

            return true;
        }

        $extension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));

        if (AssetHelper::isForbiddenFile($extension, File::mimeType($localPath) ?: null, $fileName, $localPath)) {
            $this->skipRow($rowNumber, self::ERROR_FORBIDDEN_FILE, 'path', trans($this->messages[self::ERROR_FORBIDDEN_FILE]));

            return true;
        }

        return false;
    }

    protected function hasParentSegment(string $source): bool
    {
        return in_array('..', preg_split('#[\\\\/]+#', $source) ?: [], true);
    }

    /**
     * Whether the row's conflict strategy skips or only updates the metadata of an asset that
     * already exists at its destination, which needs no source file.
     */
    protected function reusesExistingAsset(array $rowData, string $fileName): bool
    {
        $conflictStrategy = $this->import->jobInstance->filters['conflict_strategy'] ?? 'skip';

        if (! in_array($conflictStrategy, ['skip', 'update_metadata'], true)) {
            return false;
        }

        try {
            $damPath = $this->buildDamPath($this->directoryNames($rowData)[0] ?? '', $fileName);

            return Asset::where('path', $this->pathResolver->destinationPath($damPath, $fileName))->exists();
        } catch (InvalidPathException) {
            return false;
        }
    }

    public function importBatch(JobTrackBatchContract $batch): bool
    {
        Event::dispatch('data_transfer.imports.batch.import.before', $batch);

        $this->batchErrors = [];

        $this->runAsImportUser(function () use ($batch): void {
            if ($batch->jobTrack->action == Import::ACTION_DELETE) {
                $this->deleteAssets($batch);
            } else {
                $this->withTaggingTracker(fn () => $this->saveAssets($batch));
            }
        });

        $batch = $this->finishBatch($batch);

        Event::dispatch('data_transfer.imports.batch.import.after', $batch);

        return true;
    }

    /**
     * Marks the batch processed and adds its row errors to the job, which core only does for errors found
     * while validating. The job is locked first because batches of one import can run at the same time, so
     * no error is lost and exactly one batch sees that none is left and rebuilds the error report.
     */
    protected function finishBatch(JobTrackBatchContract $batch): JobTrackBatchContract
    {
        $isLastBatch = false;

        $batch = DB::transaction(function () use ($batch, &$isLastBatch): JobTrackBatchContract {
            $jobTrack = JobTrackProxy::modelClass()::query()->lockForUpdate()->findOrFail($this->import->id);

            if ($this->batchErrors !== []) {
                $errorsCount = array_sum(array_map(count(...), $this->batchErrors));

                $jobTrack->update([
                    'errors'             => $this->mergeBatchErrors($jobTrack->errors ?? []),
                    'errors_count'       => $jobTrack->errors_count + $errorsCount,
                    'invalid_rows_count' => $jobTrack->invalid_rows_count + $errorsCount,
                ]);
            }

            $batch = $this->importBatchRepository->update([
                'state'   => Import::STATE_PROCESSED,
                'summary' => [
                    'created' => $this->getCreatedItemsCount(),
                    'updated' => $this->getUpdatedItemsCount(),
                    'deleted' => $this->getDeletedItemsCount(),
                ],
            ], $batch->id);

            $isLastBatch = $jobTrack->batches()->where('state', Import::STATE_PENDING)->doesntExist();

            return $batch;
        });

        if ($isLastBatch) {
            $this->rebuildErrorReport();
        }

        return $batch;
    }

    /**
     * Adds the batch's errors to the job's, listing the rows of one message on a single line as core does.
     *
     * @param  array<int, string>  $errors
     * @return array<int, string>
     */
    protected function mergeBatchErrors(array $errors): array
    {
        $batchErrors = $this->batchErrors;

        foreach ($errors as $index => $error) {
            [$rowNumbers, $message] = $this->parseRowError($error);

            if ($rowNumbers !== [] && isset($batchErrors[$message])) {
                $errors[$index] = $this->formatRowError([...$rowNumbers, ...$batchErrors[$message]], $message);

                unset($batchErrors[$message]);
            }
        }

        foreach ($batchErrors as $message => $rowNumbers) {
            $errors[] = $this->formatRowError($rowNumbers, $message);
        }

        return $errors;
    }

    /**
     * @param  list<int>  $rowNumbers
     */
    protected function formatRowError(array $rowNumbers, string $message): string
    {
        sort($rowNumbers);

        return 'Row(s) '.implode(', ', $rowNumbers).': '.$message;
    }

    /**
     * Splits an error formatted by core's Import::getFormattedErrors() into its rows and message.
     *
     * @return array{0: list<int>, 1: string}
     */
    protected function parseRowError(string $error): array
    {
        if (! preg_match('/^Row\(s\) (\d+(?:, \d+)*): (.*)$/s', $error, $matches)) {
            return [[], $error];
        }

        return [array_map(intval(...), explode(', ', $matches[1])), $matches[2]];
    }

    /**
     * Writes the downloadable report again with the errors of every batch. The rows are already imported, so a
     * report that cannot be written is only logged.
     */
    protected function rebuildErrorReport(): void
    {
        $jobTrack = JobTrackProxy::modelClass()::query()->findOrFail($this->import->id);

        if (! $jobTrack->errors_count) {
            return;
        }

        try {
            $helper = app(Import::class)->setImport($jobTrack)->setLogger($this->jobLogger ?? JobLogger::make($jobTrack->id));
            $source = $helper->getSource();

            if (! $source) {
                return;
            }

            foreach ($jobTrack->errors ?? [] as $error) {
                [$rowNumbers, $message] = $this->parseRowError($error);

                foreach ($rowNumbers as $rowNumber) {
                    $helper->getErrorHelper()->addError($message, $rowNumber, null, $message);
                }
            }

            $helper->getTypeImporter()->setSource($source);

            $previousReport = $jobTrack->error_file_path;
            $report = $helper->uploadErrorReport();

            if ($report === null) {
                return;
            }

            $jobTrack->update(['error_file_path' => $report]);

            if ($previousReport && $previousReport !== $report) {
                Storage::disk('private')->delete($previousReport);
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * Also notes the error for the running batch, whose errors core does not save.
     */
    protected function skipRow(?int $rowNumber, string $errorCode, ?string $columnName = null, ?string $errorMessage = null): self
    {
        if ($rowNumber !== null) {
            $this->batchErrors[$errorMessage ?? $errorCode][] = $rowNumber;
        }

        return parent::skipRow($rowNumber, $errorCode, $columnName, $errorMessage);
    }

    /**
     * Rows rejected while validating are left out of the batches, so each row keeps its own number.
     */
    protected function prepareRowForDb(array $rowData): array
    {
        return parent::prepareRowForDb($rowData) + [self::ROW_NUMBER_KEY => $this->validatingRowNumber];
    }

    /**
     * Run the batch as the admin who started the import so the directory
     * permission service resolves their grants. A queued worker has no
     * authenticated admin otherwise, which would make every permission check
     * silently pass. No-op when the job has no user (CLI/system imports).
     */
    protected function runAsImportUser(callable $callback): void
    {
        $userId = $this->import->user_id ?? null;

        if (! $userId) {
            $callback();

            return;
        }

        $guard = Auth::guard('admin');
        $previous = $guard->user();

        $guard->onceUsingId($userId);
        app(DirectoryPermissionService::class)->flush();

        try {
            $callback();
        } finally {
            $guard->setUser($previous);
            app(DirectoryPermissionService::class)->flush();
        }
    }

    /**
     * All batches of one import share a tracker, so its AI tagging shows as one Job Tracker entry rather than one per image.
     * The batch holds the tracker open while it runs, so the entry cannot complete before the batch has queued its last image.
     */
    protected function withTaggingTracker(callable $callback): void
    {
        $tracker = ($this->import->jobInstance->filters['auto_tag'] ?? false) && app(AssetAutoTaggingService::class)->isEnabled()
            ? $this->openTaggingTracker()
            : null;

        $hold = $tracker ? UploadBatch::create([
            'upload_tracker_id' => $tracker->id,
            'state'             => UploadBatch::STATE_PROCESSING,
        ]) : null;

        if ($tracker) {
            UploadTracker::whereKey($tracker->id)->increment('total_files');
        }

        $this->taggingTracker = $tracker;

        try {
            $callback();
        } finally {
            $this->taggingTracker = null;

            $this->settleBatch($hold, $tracker, failed: false);
        }
    }

    /**
     * Keyed by the import's job track so concurrent batches resolve the same row; a tracker an earlier batch completed is reopened.
     */
    protected function openTaggingTracker(): UploadTracker
    {
        $tracker = UploadTracker::createOrFirst(
            ['uuid' => Uuid::uuid5(Uuid::NAMESPACE_URL, 'dam-asset-import:'.$this->import->id)->toString()],
            [
                'user_id'     => $this->import->user_id,
                'state'       => UploadTracker::STATE_PROCESSING,
                'total_files' => 0,
                'started_at'  => now(),
            ],
        );

        UploadTracker::whereKey($tracker->id)
            ->where('state', UploadTracker::STATE_COMPLETED)
            ->update(['state' => UploadTracker::STATE_PROCESSING, 'completed_at' => null]);

        return $tracker->refresh();
    }

    protected function saveAssets(JobTrackBatchContract $batch): void
    {
        $filters = $this->import->jobInstance->filters ?? [];
        $conflictStrategy = $filters['conflict_strategy'] ?? 'skip';
        $autoTag = (bool) ($filters['auto_tag'] ?? false);
        $imagesDir = (string) ($this->import->images_directory_path ?? '');

        $maxBytes = AssetHelper::getMaxUploadSizeKb() * 1024;

        $existingByPath = $this->prefetchExistingAssets($batch->data);

        $skippedCount = 0;

        foreach ($batch->data as $index => $rowData) {
            $rowNumber = (int) ($rowData[self::ROW_NUMBER_KEY] ?? $index + 1);

            $source = trim((string) $rowData['path']);
            $directories = $this->directoryNames($rowData);
            $fileName = trim((string) ($rowData['file_name'] ?? '')) ?: $this->leafName($source);
            $damPath = $this->buildDamPath($directories[0] ?? '', $fileName);
            $extraDirectories = array_slice($directories, 1);
            $isUrl = $this->isHttpUrl($source);

            $localPath = null;
            $temporary = false;

            try {
                $destination = $this->pathResolver->destinationPath($damPath, $fileName);
                $existing = $existingByPath->get($destination);

                if ($existing && $conflictStrategy === 'skip') {
                    $skippedCount++;
                    $this->logSkip($rowNumber, $damPath);

                    continue;
                }

                if ($existing && $conflictStrategy === 'update_metadata') {
                    $result = $this->ingestRow(fn (): IngestResult => $this->ingestionService->ingest(
                        localPath: '',
                        damPath: $damPath,
                        fileName: $fileName,
                        conflictStrategy: 'update_metadata',
                        autoTag: $autoTag,
                        extraDirectoryNames: $extraDirectories,
                    ), $rowData);

                    if ($result->asset) {
                        $this->updatedItemsCount++;
                    }

                    continue;
                }

                if ($isUrl) {
                    $localPath = $this->remoteMediaDownloader->download($source, $maxBytes);
                    $temporary = true;
                } else {
                    $localPath = $this->resolveServerFile($imagesDir, $source, $fileName);
                }

                if ($localPath === null) {
                    $this->skipRow($rowNumber, self::ERROR_MEDIA_SOURCE_NOT_FOUND, 'path', trans($this->messages[self::ERROR_MEDIA_SOURCE_NOT_FOUND]));

                    continue;
                }

                $result = $this->ingestRow(fn (): IngestResult => $this->ingestionService->ingest(
                    localPath: $localPath,
                    damPath: $damPath,
                    fileName: $fileName,
                    conflictStrategy: $conflictStrategy,
                    autoTag: $autoTag,
                    extraDirectoryNames: $extraDirectories,
                    tracker: $this->taggingTracker,
                ), $rowData);

                if ($result->status === 'skipped' || ! $result->asset) {
                    continue;
                }

                if ($result->status === 'created') {
                    $this->createdItemsCount++;
                } else {
                    $this->updatedItemsCount++;
                }
            } catch (InvalidMediaUrlException) {
                $this->skipRow($rowNumber, self::ERROR_URL_INVALID, 'url', trans($this->messages[self::ERROR_URL_INVALID]));
            } catch (BlockedMediaHostException) {
                $this->skipRow($rowNumber, self::ERROR_URL_BLOCKED, 'url', trans($this->messages[self::ERROR_URL_BLOCKED]));
            } catch (UnreachableMediaException) {
                $this->skipRow($rowNumber, self::ERROR_URL_UNREACHABLE, 'url', trans($this->messages[self::ERROR_URL_UNREACHABLE]));
            } catch (MediaTooLargeException) {
                $this->skipRow($rowNumber, self::ERROR_FILE_TOO_LARGE, 'path', trans($this->messages[self::ERROR_FILE_TOO_LARGE]));
            } catch (ForbiddenMediaException) {
                $this->skipRow($rowNumber, self::ERROR_FORBIDDEN_FILE, 'path', trans($this->messages[self::ERROR_FORBIDDEN_FILE]));
            } catch (InvalidPathException) {
                $this->skipRow($rowNumber, self::ERROR_PATH_NOT_FOUND, 'path', trans($this->messages[self::ERROR_PATH_NOT_FOUND]));
            } catch (DirectoryAccessDeniedException) {
                $this->skipRow($rowNumber, self::ERROR_DIRECTORY_FORBIDDEN, 'directory', trans($this->messages[self::ERROR_DIRECTORY_FORBIDDEN]));
            } catch (\Throwable $e) {
                report($e);

                $this->skipRow($rowNumber, self::ERROR_IMPORT_FAILED, 'path', trans($this->messages[self::ERROR_IMPORT_FAILED]));
            } finally {
                if ($temporary && $localPath !== null && is_file($localPath)) {
                    @unlink($localPath);
                }
            }
        }

        if ($skippedCount > 0) {
            $this->logSkipSummary($batch->id, $skippedCount);
        }
    }

    /**
     * Ingest one row and apply its tags and properties as a single unit: when any
     * step fails the database work is rolled back, a newly stored file is
     * removed, an overwritten file is put back and the storage folders the row
     * created are dropped, so a failed row leaves nothing behind.
     *
     * @param  callable(): IngestResult  $ingest
     */
    protected function ingestRow(callable $ingest, array $rowData): IngestResult
    {
        $result = null;

        try {
            return DB::transaction(function () use ($ingest, $rowData, &$result): IngestResult {
                $result = $ingest();

                if ($result->status !== 'skipped' && $result->asset) {
                    $this->applyTags($result->asset, $rowData);
                    $this->applyProperties($result->asset, $rowData);
                }

                return $result;
            });
        } catch (\Throwable $e) {
            if ($result?->status === 'created' && $result->asset) {
                $this->ingestionService->discardStoredFile($result->asset->path);
            }

            $this->ingestionService->restoreOverwrittenFile();
            $this->ingestionService->forgetResolvedDirectories();

            throw $e;
        }
    }

    /**
     * @param  iterable<int, array<string, mixed>>  $rows
     * @return Collection<string, Asset>
     */
    protected function prefetchExistingAssets(iterable $rows): Collection
    {
        $destinations = [];

        foreach ($rows as $rowData) {
            try {
                $fileName = trim((string) ($rowData['file_name'] ?? '')) ?: $this->leafName(trim((string) ($rowData['path'] ?? '')));
                $directories = $this->directoryNames($rowData);
                $damPath = $this->buildDamPath($directories[0] ?? '', $fileName);
                $destinations[] = $this->pathResolver->destinationPath($damPath, $fileName);
            } catch (\Throwable) {
            }
        }

        if ($destinations === []) {
            return collect();
        }

        return Asset::whereIn('path', array_values(array_unique($destinations)))->get()->keyBy('path');
    }

    protected function logSkip(int $rowNumber, string $damPath): void
    {
        $this->jobLogger?->info(trans($this->messages[self::ERROR_ASSET_EXISTS], ['row' => $rowNumber, 'path' => $damPath]));
    }

    protected function logSkipSummary(int $batchId, int $skippedCount): void
    {
        $this->jobLogger?->info(trans('dam::app.data-transfer.importers.assets.validation.errors.asset-already-exists-summary', ['batch' => $batchId, 'count' => $skippedCount]));
    }

    protected function isHttpUrl(string $value): bool
    {
        $scheme = strtolower((string) parse_url($value, PHP_URL_SCHEME));

        return in_array($scheme, ['http', 'https'], true) && parse_url($value, PHP_URL_HOST);
    }

    protected function resolveServerFile(string $imagesDir, string $source, ?string $fileName): ?string
    {
        $base = realpath(Storage::disk('local')->path('public/'.trim($imagesDir, '/')));

        if ($base === false) {
            return null;
        }

        $candidates = array_values(array_filter([
            ltrim($source, '/'),
            $fileName !== null ? ltrim($fileName, '/') : null,
            basename($source),
        ]));

        foreach ($candidates as $candidate) {
            if (str_contains($candidate, '..')) {
                continue;
            }

            $real = realpath($base.DIRECTORY_SEPARATOR.$candidate);

            if ($real !== false && str_starts_with($real, $base.DIRECTORY_SEPARATOR) && is_file($real)) {
                return $real;
            }
        }

        return null;
    }

    /**
     * @return array<int, string>
     */
    protected function directoryNames(array $rowData): array
    {
        return array_values(array_filter(array_map(trim(...), explode(',', (string) ($rowData['directory'] ?? ''))), 'strlen'));
    }

    protected function leafName(string $source): string
    {
        $path = (string) (parse_url($source, PHP_URL_PATH) ?: $source);

        return basename(str_replace('\\', '/', $path));
    }

    protected function buildDamPath(string $directoryTree, string $fileName): string
    {
        $prefix = Directory::ASSETS_DIRECTORY;

        $tree = trim(str_replace('\\', '/', $directoryTree), '/');

        if ($tree === $prefix) {
            $tree = '';
        } elseif (str_starts_with($tree, $prefix.'/')) {
            $tree = ltrim(substr($tree, strlen($prefix)), '/');
        }

        return $prefix.'/'.($tree === '' ? '' : $tree.'/').$fileName;
    }

    protected function applyTags(Asset $asset, array $rowData): void
    {
        $tags = array_filter(array_map(trim(...), explode(',', (string) ($rowData['tags'] ?? ''))), 'strlen');

        if ($tags === []) {
            return;
        }

        $this->assetTagRepository->attachTagsByName($asset, $tags);
    }

    /**
     * Decode the "properties" column: an empty value is no properties, valid
     * input is a JSON list of objects, and anything else returns null.
     *
     * @return array<int, array<string, mixed>>|null
     */
    protected function decodeProperties(array $rowData): ?array
    {
        $raw = trim((string) ($rowData['properties'] ?? ''));

        if ($raw === '') {
            return [];
        }

        $properties = json_decode($raw, true);

        if (! is_array($properties) || ! array_is_list($properties)) {
            return null;
        }

        foreach ($properties as $property) {
            if (! is_array($property) || (array_is_list($property) && $property !== [])) {
                return null;
            }
        }

        return $properties;
    }

    /**
     * Record a properties_invalid row error when the "properties" column cannot be decoded.
     */
    protected function rejectInvalidProperties(array $rowData, int $rowNumber): bool
    {
        if ($this->decodeProperties($rowData) !== null) {
            return false;
        }

        $this->skipRow($rowNumber, self::ERROR_PROPERTIES_INVALID, 'properties', trans($this->messages[self::ERROR_PROPERTIES_INVALID]));

        return true;
    }

    protected function applyProperties(Asset $asset, array $rowData): void
    {
        $properties = $this->decodeProperties($rowData);

        if (! $properties) {
            return;
        }

        $existingProperties = AssetProperty::query()
            ->where('dam_asset_id', $asset->id)
            ->get()
            ->keyBy(fn (AssetProperty $property): string => $property->name.'|'.$property->language);

        foreach ($properties as $property) {
            $name = trim((string) ($property['name'] ?? ''));

            if ($name === '') {
                continue;
            }

            $language = trim((string) ($property['language'] ?? '')) ?: $this->defaultPropertyLocale();

            $existing = $existingProperties->get($name.'|'.$language);

            $payload = [
                'dam_asset_id'  => $asset->id,
                'name'          => $name,
                'type'          => $property['type'] ?? null,
                'language'      => $language,
                'value'         => $property['value'] ?? null,
                'is_filterable' => (bool) ($property['is_filterable'] ?? false),
                'sort_order'    => (int) ($property['sort_order'] ?? 0),
            ];

            if ($existing) {
                $this->assetPropertyRepository->update($payload, $existing->id);
            } else {
                $this->assetPropertyRepository->create($payload);
            }
        }
    }

    protected function defaultPropertyLocale(): string
    {
        return $this->defaultPropertyLocale ??= core()->getDefaultLocaleCodeFromDefaultChannel();
    }

    protected function deleteAssets(JobTrackBatchContract $batch): void
    {
        $disk = Directory::getAssetDisk();

        $previewDirectories = AssetHelper::previewSizeDirectories($disk);

        foreach ($batch->data as $index => $rowData) {
            $rowNumber = (int) ($rowData[self::ROW_NUMBER_KEY] ?? $index + 1);

            $directories = $this->directoryNames($rowData);
            $fileName = trim((string) ($rowData['file_name'] ?? '')) ?: $this->leafName(trim((string) $rowData['path']));

            $target = $directories !== []
                ? $this->buildDamPath($directories[0], $fileName)
                : $this->normalizePath((string) $rowData['path']);

            $asset = $this->assetRepository->findOneByField('path', $target);

            if (! $asset) {
                $this->skipRow($rowNumber, self::ERROR_ASSET_NOT_FOUND, 'path', trans($this->messages[self::ERROR_ASSET_NOT_FOUND]));

                continue;
            }

            if ($asset->resources()->exists()) {
                $this->skipRow($rowNumber, self::ERROR_ASSET_HAS_RESOURCES, 'path', trans($this->messages[self::ERROR_ASSET_HAS_RESOURCES]));

                continue;
            }

            if (! $this->canWriteAsset($asset)) {
                $this->skipRow($rowNumber, self::ERROR_DIRECTORY_FORBIDDEN, 'directory', trans($this->messages[self::ERROR_DIRECTORY_FORBIDDEN]));

                continue;
            }

            Storage::disk($disk)->delete($asset->path);

            AssetHelper::clearDerivatives($asset->path, $disk, $previewDirectories);

            $this->assetRepository->delete($asset->id);

            $this->deletedItemsCount++;
        }
    }

    protected function normalizePath(string $path): string
    {
        $path = trim($path);

        $prefix = Directory::ASSETS_DIRECTORY.'/';

        return str_starts_with($path, $prefix) ? $path : $prefix.$path;
    }

    /**
     * The importing user may delete an asset only when they have write access to
     * at least one directory it lives in. Bypass roles (all-directories) and
     * system imports with no user are always allowed.
     */
    protected function canWriteAsset(Asset $asset): bool
    {
        if ($this->permissionService->bypass()) {
            return true;
        }

        foreach ($asset->directories()->pluck('dam_directories.id') as $directoryId) {
            if ($this->permissionService->canAccess((int) $directoryId)) {
                return true;
            }
        }

        return false;
    }
}

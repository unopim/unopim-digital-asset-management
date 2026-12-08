<?php

use Illuminate\Support\Facades\Storage;
use Webkul\DAM\Exceptions\MediaTooLargeException;
use Webkul\DAM\Exceptions\UnreachableMediaException;
use Webkul\DAM\Helpers\Importers\Asset\Importer;
use Webkul\DAM\Models\Asset;
use Webkul\DAM\Models\Directory;
use Webkul\DAM\Services\RemoteMediaDownloader;
use Webkul\DataTransfer\Helpers\Import;
use Webkul\DataTransfer\Jobs\Import\ImportTrackBatch;
use Webkul\DataTransfer\Models\JobInstances;
use Webkul\DataTransfer\Models\JobTrack;
use Webkul\User\Models\Admin;
use Webkul\User\Models\Role;

const BATCH_ERRORS_HEADER = "path,directory,file_name,tags,properties\n";

beforeEach(function () {
    $this->damResetAssetTables();
    Storage::fake('private');
    Storage::fake('local');
    Storage::fake(Directory::getAssetDisk());
    Storage::disk('local')->makeDirectory('public/qa-batch');
    Directory::create(['name' => 'Root', 'parent_id' => null]);
    Storage::disk(Directory::getAssetDisk())->makeDirectory('assets/Root');
});

/**
 * Runs a CSV through the same queued jobs as "Import Now", on the sync queue.
 */
function runQueuedAssetImport(string $rows, string $action = Import::ACTION_APPEND, ?int $userId = null): JobTrack
{
    Storage::disk('private')->put('import/batch-errors.csv', BATCH_ERRORS_HEADER.$rows);

    $settings = [
        'type'                  => 'import',
        'action'                => $action,
        'validation_strategy'   => Import::VALIDATION_STRATEGY_SKIP_ERRORS,
        'allowed_errors'        => 10,
        'field_separator'       => ',',
        'file_path'             => 'import/batch-errors.csv',
        'images_directory_path' => 'qa-batch',
    ];

    $jobInstance = JobInstances::factory()->create($settings + [
        'code'        => 'qa-batch-'.uniqid(),
        'entity_type' => Importer::ENTITY_TYPE,
        'filters'     => ['conflict_strategy' => 'skip', 'auto_tag' => false],
    ]);

    $jobTrack = JobTrack::factory()->create($settings + [
        'job_instances_id' => $jobInstance->id,
        'state'            => Import::STATE_PENDING,
        'meta'             => $jobInstance->toArray(),
        'user_id'          => $userId ?? Admin::factory()->create(['role_id' => Role::query()->where('permission_type', 'all')->value('id')])->id,
    ]);

    app()->call([new ImportTrackBatch($jobTrack), 'handle']);

    return $jobTrack->refresh();
}

function batchErrorMessage(string $key): string
{
    return trans('dam::app.data-transfer.importers.assets.validation.errors.'.$key);
}

/**
 * Error column of the downloadable report, keyed by the row's path column.
 *
 * @return array<string, string>
 */
function batchErrorReport(JobTrack $job): array
{
    expect($job->error_file_path)->not->toBeNull();

    $handle = fopen(Storage::disk('private')->path($job->error_file_path), 'r');
    $header = fgetcsv($handle, escape: '\\');
    $report = [];

    while ($row = fgetcsv($handle, escape: '\\')) {
        $row = array_combine($header, $row);
        $report[$row['path']] = $row['error'];
    }

    fclose($handle);

    return $report;
}

function putBatchPng(string $name): void
{
    $image = imagecreatetruecolor(2, 2);
    ob_start();
    imagepng($image);
    Storage::disk('local')->put('public/qa-batch/'.$name, ob_get_clean());
}

it('reports a link on a blocked host', function () {
    $job = runQueuedAssetImport("http://127.0.0.1/a.png,Root/QA,a.png,,\n");

    expect($job->state)->toBe(Import::STATE_COMPLETED)
        ->and($job->errors_count)->toBe(1)
        ->and($job->invalid_rows_count)->toBe(1)
        ->and($job->errors)->toBe(['Row(s) 1: '.batchErrorMessage('url-blocked')])
        ->and(batchErrorReport($job))->toBe(['http://127.0.0.1/a.png' => batchErrorMessage('url-blocked')]);
});

it('reports a link whose download fails', function (string $exception, string $message) {
    $this->mock(RemoteMediaDownloader::class)->shouldReceive('download')->andThrow(new $exception('failed'));

    $job = runQueuedAssetImport("https://example.com/a.png,Root/QA,a.png,,\n");

    expect($job->errors)->toBe(['Row(s) 1: '.batchErrorMessage($message)])
        ->and($job->errors_count)->toBe(1)
        ->and(batchErrorReport($job))->toBe(['https://example.com/a.png' => batchErrorMessage($message)]);
})->with([
    'unreachable' => [UnreachableMediaException::class, 'url-unreachable'],
    'too large'   => [MediaTooLargeException::class, 'file-too-large'],
    'unexpected'  => [RuntimeException::class, 'import-failed'],
]);

it('reports a delete row whose asset does not exist', function () {
    $job = runQueuedAssetImport("nope.png,Root/QA,nope.png,,\n", Import::ACTION_DELETE);

    expect($job->errors_count)->toBe(1)
        ->and($job->errors)->toBe(['Row(s) 1: '.batchErrorMessage('asset-not-found')])
        ->and(batchErrorReport($job))->toBe(['nope.png' => batchErrorMessage('asset-not-found')]);
});

it('reports a delete row whose asset is linked to another record', function () {
    putBatchPng('used.png');
    runQueuedAssetImport("used.png,Root/QA,used.png,,\n");
    $asset = Asset::where('file_name', 'used.png')->firstOrFail();
    $asset->resources()->create(['dam_asset_id' => $asset->id, 'related_field' => 'image', 'resource_id' => 1, 'resource_type' => 'product']);

    $job = runQueuedAssetImport("used.png,Root/QA,used.png,,\n", Import::ACTION_DELETE);

    expect($job->errors)->toBe(['Row(s) 1: '.batchErrorMessage('asset-has-resources')])
        ->and(Asset::whereKey($asset->id)->exists())->toBeTrue();
});

it('reports a row for a directory the importing user cannot write to', function () {
    putBatchPng('a.png');
    $role = Role::factory()->create(['permission_type' => 'custom', 'permissions' => ['dam', 'data_transfer']]);

    $job = runQueuedAssetImport("a.png,Root/Private,a.png,,\n", userId: Admin::factory()->create(['role_id' => $role->id])->id);

    expect($job->errors)->toBe(['Row(s) 1: '.batchErrorMessage('directory-forbidden')])
        ->and(Asset::count())->toBe(0);
});

it('keeps file row numbers and validation errors when rows fail across several batches', function () {
    config(['import.batch_size' => 2]);
    putBatchPng('ok1.png');
    putBatchPng('ok2.png');

    $job = runQueuedAssetImport(implode("\n", [
        'gone.png,Root/QA,gone.png,,',
        'http://127.0.0.1/b.png,Root/QA,b.png,,',
        'ok1.png,Root/QA,ok1.png,,',
        'http://127.0.0.1/d.png,Root/QA,d.png,,',
        'http://127.0.0.1/e.png,Root/QA,e.png,,',
        'ok2.png,Root/QA,ok2.png,,',
    ])."\n");

    expect($job->state)->toBe(Import::STATE_COMPLETED)
        ->and($job->batches()->count())->toBe(3)
        ->and((int) $job->summary['created'])->toBe(2)
        ->and($job->errors_count)->toBe(4)
        ->and($job->invalid_rows_count)->toBe(4)
        ->and($job->errors)->toBe([
            'Row(s) 1: '.batchErrorMessage('media-source-not-found'),
            'Row(s) 2, 4, 5: '.batchErrorMessage('url-blocked'),
        ])
        ->and(batchErrorReport($job))->toBe([
            'gone.png'               => batchErrorMessage('media-source-not-found'),
            'http://127.0.0.1/b.png' => batchErrorMessage('url-blocked'),
            'ok1.png'                => '',
            'http://127.0.0.1/d.png' => batchErrorMessage('url-blocked'),
            'http://127.0.0.1/e.png' => batchErrorMessage('url-blocked'),
            'ok2.png'                => '',
        ])
        ->and(Storage::disk('private')->files('imports'))->toBe([$job->error_file_path]);
});

it('writes the report once the last batch ends, even when that batch has no error', function () {
    config(['import.batch_size' => 1]);
    putBatchPng('ok.png');

    $job = runQueuedAssetImport("http://127.0.0.1/a.png,Root/QA,a.png,,\nok.png,Root/QA,ok.png,,\n");

    expect(batchErrorReport($job))->toBe(['http://127.0.0.1/a.png' => batchErrorMessage('url-blocked'), 'ok.png' => '']);
});

it('reports nothing when every row imports', function () {
    putBatchPng('ok.png');

    $job = runQueuedAssetImport("ok.png,Root/QA,ok.png,,\n");

    expect($job->state)->toBe(Import::STATE_COMPLETED)
        ->and($job->errors_count)->toBe(0)
        ->and($job->errors)->toBe([])
        ->and($job->error_file_path)->toBeNull()
        ->and(Asset::count())->toBe(1);
});

<?php

use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Webkul\DAM\Helpers\Importers\Asset\Importer;
use Webkul\DAM\Models\Asset;
use Webkul\DAM\Models\Directory;
use Webkul\DataTransfer\Helpers\Import;
use Webkul\DataTransfer\Models\JobInstances;
use Webkul\DataTransfer\Models\JobTrack;
use Webkul\User\Models\Admin;
use Webkul\User\Models\Role;

const MISSING_SOURCE_PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+M8AAAMBAQDJ/pLvAAAAAElFTkSuQmCC';

beforeEach(function () {
    $this->damResetAssetTables();
    Storage::fake('private');
    Storage::fake('local');
    Storage::fake(Directory::getAssetDisk());
    Storage::disk('local')->makeDirectory('public/qa-ie1');
    Bus::fake();
});

/**
 * Validates a CSV through the real import helper, as "Import Now" does, then imports the valid rows.
 */
function runAssetCsvImport(string $csv, string $conflict = 'skip', ?string $zipPath = null): JobTrack
{

    $filePath = $zipPath ?? 'import/assets.csv';

    if ($zipPath === null) {
        Storage::disk('private')->put($filePath, $csv);
    }

    $jobInstance = JobInstances::factory()->create([
        'code'                  => 'qa-assets-'.uniqid(),
        'entity_type'           => Importer::ENTITY_TYPE,
        'type'                  => 'import',
        'action'                => Import::ACTION_APPEND,
        'field_separator'       => ',',
        'file_path'             => $filePath,
        'images_directory_path' => 'qa-ie1',
        'filters'               => ['conflict_strategy' => $conflict, 'auto_tag' => false],
    ]);

    $jobTrack = JobTrack::factory()->create([
        'job_instances_id'      => $jobInstance->id,
        'type'                  => 'import',
        'action'                => Import::ACTION_APPEND,
        'validation_strategy'   => 'skip-erros',
        'allowed_errors'        => 1000,
        'field_separator'       => ',',
        'file_path'             => $filePath,
        'images_directory_path' => 'qa-ie1',
        'state'                 => Import::STATE_PENDING,
        'user_id'               => Admin::factory()->create(['role_id' => Role::query()->where('permission_type', 'all')->value('id')])->id,
    ]);

    if ($zipPath !== null) {
        // The job factories fake the default disk; on a real install the public disk is the local
        // disk's "public" folder, which is where the importer reads bundle media from.
        config(['filesystems.disks.public.root' => Storage::disk('local')->path('public')]);
        Storage::forgetDisk('public');
    }

    $helper = app(Import::class)->setImport($jobTrack)->setLogger(app('log')->channel('single'));

    $helper->validate();

    if ($helper->isValid()) {
        $helper->started();

        foreach ($jobTrack->refresh()->batches as $batch) {
            $helper->start($batch);
        }

        $helper->completed();
    }

    return $jobTrack->refresh();
}

function mediaSourceNotFound(): string
{
    return trans('dam::app.data-transfer.importers.assets.validation.errors.media-source-not-found');
}

it('reports every row whose file is missing from the images directory, with an error report', function () {
    $job = runAssetCsvImport("path,directory,file_name,tags,properties\ngone1.png,Root/QA,a.png,,\ngone2.png,Root/QA,b.png,,\ngone3.png,Root/QA,c.png,,\n");

    expect($job->errors_count)->toBe(3)
        ->and($job->invalid_rows_count)->toBe(3)
        ->and($job->error_file_path)->not->toBeNull()
        ->and($job->errors)->toBe(['Row(s) 1, 2, 3: '.mediaSourceNotFound()])
        ->and(Asset::count())->toBe(0);

    Storage::disk('private')->assertExists($job->error_file_path);
    $report = Storage::disk('private')->get($job->error_file_path);
    $csvMessage = str_replace('"', '""', mediaSourceNotFound());

    foreach (['gone1.png', 'gone2.png', 'gone3.png'] as $file) {
        expect($report)->toContain('"'.$file.'"')->toContain($csvMessage);
    }

    expect(substr_count($report, $csvMessage))->toBe(3);
});

it('reports blocked file types and paths outside the images directory', function () {
    Storage::disk('local')->put('public/qa-ie1/shell.php', '<?php echo 1;');
    Storage::disk('local')->put('public/qa-ie1/page.html', '<html><script>alert(1)</script></html>');
    Storage::disk('local')->put('secret.png', base64_decode(MISSING_SOURCE_PNG));

    $job = runAssetCsvImport("path,directory,file_name,tags,properties\nshell.php,Root/QA,,,\npage.html,Root/QA,,,\n../../etc/passwd,Root/QA,,,\n../../secret.png,Root/QA,secret.png,,\n");

    $forbidden = trans('dam::app.data-transfer.importers.assets.validation.errors.forbidden-file');

    expect($job->errors_count)->toBe(4)
        ->and($job->invalid_rows_count)->toBe(4)
        ->and($job->error_file_path)->not->toBeNull()
        ->and($job->errors)->toContain('Row(s) 1, 2: '.$forbidden)
        ->and($job->errors)->toContain('Row(s) 3, 4: '.mediaSourceNotFound())
        ->and(Asset::count())->toBe(0);
});

it('imports the valid rows and keeps the errors of the missing ones on the completed job', function () {
    Storage::disk('local')->put('public/qa-ie1/logo.png', base64_decode(MISSING_SOURCE_PNG));

    $job = runAssetCsvImport("path,directory,file_name,tags,properties\nlogo.png,Root/QA,logo.png,,\ngone.png,Root/QA,gone.png,,\n");

    expect($job->state)->toBe(Import::STATE_COMPLETED)
        ->and((int) $job->summary['created'])->toBe(1)
        ->and($job->errors_count)->toBe(1)
        ->and($job->errors)->toBe(['Row(s) 2: '.mediaSourceNotFound()])
        ->and($job->error_file_path)->not->toBeNull()
        ->and(Asset::where('file_name', 'logo.png')->exists())->toBeTrue();
});

it('does not need the file again for a row that skips or updates an existing asset', function (string $conflict) {
    Storage::disk('local')->put('public/qa-ie1/logo.png', base64_decode(MISSING_SOURCE_PNG));
    runAssetCsvImport("path,directory,file_name,tags,properties\nlogo.png,Root/QA,logo.png,,\n");

    Storage::disk('local')->delete('public/qa-ie1/logo.png');

    $job = runAssetCsvImport("path,directory,file_name,tags,properties\nlogo.png,Root/QA,logo.png,blue,\n", $conflict);

    expect($job->errors_count)->toBe(0)
        ->and($job->state)->toBe(Import::STATE_COMPLETED);
})->with(['skip', 'update_metadata']);

it('still reports a missing file when the existing asset would be overwritten', function () {
    Storage::disk('local')->put('public/qa-ie1/logo.png', base64_decode(MISSING_SOURCE_PNG));
    runAssetCsvImport("path,directory,file_name,tags,properties\nlogo.png,Root/QA,logo.png,,\n");

    Storage::disk('local')->delete('public/qa-ie1/logo.png');

    $job = runAssetCsvImport("path,directory,file_name,tags,properties\nlogo.png,Root/QA,logo.png,,\n", 'overwrite');

    expect($job->errors_count)->toBe(1)
        ->and($job->errors)->toBe(['Row(s) 1: '.mediaSourceNotFound()]);
});

it('reports a missing file in an uploaded zip bundle and imports the bundled ones', function () {

    $archive = Storage::disk('private')->path('import/assets.zip');
    @mkdir(dirname($archive), 0755, true);

    $zip = new ZipArchive;
    $zip->open($archive, ZipArchive::CREATE);
    $zip->addFromString('assets.csv', "path,directory,file_name,tags,properties\nlogo.png,Root/QA,logo.png,,\ngone.png,Root/QA,gone.png,,\n");
    $zip->addFromString('logo.png', base64_decode(MISSING_SOURCE_PNG));
    $zip->close();

    $job = runAssetCsvImport('', 'skip', 'import/assets.zip');

    expect($job->state)->toBe(Import::STATE_COMPLETED)
        ->and((int) $job->summary['created'])->toBe(1)
        ->and($job->errors_count)->toBe(1)
        ->and($job->errors)->toBe(['Row(s) 2: '.mediaSourceNotFound()]);
});

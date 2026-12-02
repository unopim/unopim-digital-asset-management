<?php

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Webkul\DAM\Models\Asset;
use Webkul\DAM\Models\Directory;
use Webkul\DAM\Validators\JobInstances\Export\AssetJobValidator;
use Webkul\DataTransfer\Buffer\FileBuffer;
use Webkul\DataTransfer\Jobs\Export\ExportTrackBatch;
use Webkul\DataTransfer\Models\JobInstances;
use Webkul\DataTransfer\Models\JobTrack;
use Webkul\User\Models\Admin;
use Webkul\User\Models\Role;

beforeEach(function () {
    $this->damResetAssetTables();
    Storage::fake('private');
    Storage::fake(Directory::getAssetDisk());

    Asset::factory()->create([
        'path'      => 'assets/Root/logo.png',
        'file_name' => 'logo.png',
        'file_type' => 'image',
        'mime_type' => 'image/png',
        'extension' => 'png',
        'file_size' => 70,
    ]);
});

/**
 * Runs an asset export the way "Export Now" does and returns the written file's name and lines.
 *
 * @return array{0: string, 1: array<int, string>}
 */
function runAssetExport(array $filters): array
{
    $jobInstance = JobInstances::factory()->create([
        'code'            => 'asset_output',
        'entity_type'     => 'assets',
        'type'            => 'export',
        'action'          => 'export',
        'field_separator' => ',',
        'file_path'       => '',
        'filters'         => array_merge(['file_format' => 'Csv', 'with_media' => '0'], $filters),
    ]);

    $jobTrack = JobTrack::factory()->create([
        'job_instances_id' => $jobInstance->id,
        'type'             => 'export',
        'action'           => 'export',
        'state'            => 'pending',
        'field_separator'  => ',',
        'file_path'        => '',
        'meta'             => $jobInstance->toArray(),
        'user_id'          => Admin::factory()->create(['role_id' => Role::query()->where('permission_type', 'all')->value('id')])->id,
    ]);

    ExportTrackBatch::dispatchSync($jobTrack);

    $path = (string) $jobTrack->refresh()->file_path;

    // The export writer goes straight to the private storage folder, which no disk fake covers.
    $localPath = storage_path(FileBuffer::PRIVATE_STORAGE_PATH.$path);
    $lines = preg_split('/\r?\n/', trim((string) file_get_contents($localPath)));

    File::deleteDirectory(dirname($localPath, 2));

    return [basename($path), $lines];
}

it('offers the product Output options on the asset export', function () {
    $names = array_column(config('exporters.assets.filters.fields'), 'name');

    expect($names)->toContain('header_row', 'use_labels', 'date_format', 'file_path')
        ->not->toContain('with_associations');
});

it('writes column codes and the stored file type by default', function () {
    [$fileName, $lines] = runAssetExport([]);

    expect($fileName)->toBe('asset_output-assets.csv')
        ->and($lines[0])->toBe('path,directory,file_name,tags,properties,file_type,file_size,mime_type,extension')
        ->and($lines[1])->toContain('assets/Root/logo.png')->toContain(',image,');
});

it('writes readable column names and file types with Use Labels', function () {
    [, $lines] = runAssetExport(['use_labels' => '1']);

    expect($lines[0])->toBe('Path,Directory,"File Name",Tags,Properties,"File Type","File Size","MIME Type",Extension')
        ->and($lines[1])->toContain(',Image,');
});

it('leaves the header row out when Header Row is off', function () {
    [, $lines] = runAssetExport(['header_row' => '0']);

    expect($lines)->toHaveCount(1)
        ->and($lines[0])->toStartWith('assets/Root/logo.png');
});

it('names the file from the File Name pattern and Date Format', function () {
    [$fileName] = runAssetExport(['file_path' => '[code]_[entity_type]_[date]', 'date_format' => 'd/m/Y']);

    expect($fileName)->toBe('asset_output_assets_'.now()->format('d-m-Y').'.csv');
});

it('rejects output option values the export does not support', function (string $field, string $value) {
    $validator = app(AssetJobValidator::class);

    expect(fn () => $validator->validate(['filters' => ['file_format' => 'Csv', $field => $value]]))
        ->toThrow(ValidationException::class);
})->with([
    ['header_row', 'yes'],
    ['use_labels', '2'],
    ['date_format', 'Y.m.d'],
]);

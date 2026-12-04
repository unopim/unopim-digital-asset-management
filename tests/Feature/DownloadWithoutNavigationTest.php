<?php

use Illuminate\Support\Facades\Storage;
use Webkul\DAM\Models\Asset;
use Webkul\DAM\Models\DamConfiguration;
use Webkul\DAM\Models\Directory;

beforeEach(function () {
    $this->loginAsAdmin();
});

it('starts downloads through a download link instead of navigating the page', function (bool $explorer) {
    DamConfiguration::updateOrCreate(['key' => 'DAM_EXPLORER_ENABLED'], ['value' => $explorer ? '1' : '0']);

    $html = $this->get(route('admin.dam.index'))->assertOk()->getContent();

    expect($html)->toContain('window.damStartDownload = function (url)')
        ->toContain("link.setAttribute('download', '')")
        ->toContain('window.damStartDownload(url)')
        ->not->toContain('window.location.href = url')
        ->not->toContain("'_self')");
})->with(['tree view' => false, 'explorer view' => true]);

it('downloads from the asset edit page without navigating the page', function () {
    $asset = Asset::factory()->create(['file_type' => 'document', 'extension' => 'pdf']);

    $html = $this->get(route('admin.dam.assets.edit', $asset->id))->assertOk()->getContent();

    expect($html)->toContain('window.damStartDownload = function (url)')
        ->toContain('window.damDownloadChecked(this, downloadLink)')
        ->toContain('window.damDownloadAsset(this, this.selectedItem.id)')
        ->not->toContain("window.open(downloadLink, '_self')");
});

it('checks an asset download before saving it, without sending the file', function () {
    $disk = Directory::getAssetDisk();
    Storage::fake($disk);
    Storage::disk($disk)->put('assets/Root/check-me.pdf', 'pdf-bytes');
    $asset = Asset::factory()->create(['file_name' => 'check-me.pdf', 'path' => 'assets/Root/check-me.pdf', 'extension' => 'pdf']);

    $this->getJson(route('admin.dam.assets.download', $asset->id).'?check=1')->assertNoContent();

    $this->getJson(route('admin.dam.assets.download', 999999).'?check=1')->assertNotFound();
});

<?php

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\ImageManager;
use Webkul\DAM\Models\Asset;
use Webkul\DAM\Models\Directory;

beforeEach(function () {
    $this->loginAsAdmin();
    $this->disk = Directory::getAssetDisk();
    Storage::fake($this->disk);
});

function customDownloadImageAsset(string $disk): Asset
{
    $file = UploadedFile::fake()->image('photo.png', 200, 200);
    $path = 'assets/Root/photo-'.uniqid().'.png';
    Storage::disk($disk)->put($path, file_get_contents($file->getRealPath()));

    return Asset::factory()->create([
        'file_name' => basename($path),
        'path'      => $path,
        'extension' => 'png',
        'file_type' => 'image',
    ]);
}

function customDownloadUrl(Asset $asset, string $query): string
{
    return route('admin.dam.assets.custom_download', $asset->id).'?'.$query;
}

it('refuses a width or height that is not a positive number', function () {
    $asset = customDownloadImageAsset($this->disk);

    $this->get(customDownloadUrl($asset, 'width=abc&height=-5'))
        ->assertUnprocessable()
        ->assertJsonStructure(['message', 'errors' => ['width', 'height']]);
});

it('refuses a width or height above the image editor size limit', function () {
    $asset = customDownloadImageAsset($this->disk);

    $this->get(customDownloadUrl($asset, 'width=999999&height=999999'))
        ->assertUnprocessable()
        ->assertJsonStructure(['errors' => ['width', 'height']]);
});

it('refuses a size whose scaled result exceeds the megapixel limit', function () {
    config(['dam.image_edit.max_megapixels' => 1]);
    $asset = customDownloadImageAsset($this->disk);

    $this->get(customDownloadUrl($asset, 'width=2000'))
        ->assertUnprocessable()
        ->assertJsonStructure(['errors' => ['width']]);
});

it('refuses a format that is not an image format', function () {
    $asset = customDownloadImageAsset($this->disk);

    $this->get(customDownloadUrl($asset, 'format=php'))
        ->assertUnprocessable()
        ->assertJsonStructure(['errors' => ['format']]);
});

it('refuses array values instead of failing', function () {
    $asset = customDownloadImageAsset($this->disk);

    $this->get(customDownloadUrl($asset, 'format[]=png&width[]=10'))
        ->assertUnprocessable()
        ->assertJsonStructure(['errors' => ['format', 'width']]);
});

it('downloads the image resized to a valid size', function () {
    $asset = customDownloadImageAsset($this->disk);

    $response = $this->get(customDownloadUrl($asset, 'format=jpg&width=100&height=100'));

    $response->assertOk()->assertHeader('Content-Type', 'image/jpeg');
    expect($response->headers->get('Content-Disposition'))->toContain(pathinfo($asset->file_name, PATHINFO_FILENAME).'.jpg');

    $image = (new ImageManager(new Driver))->decode($response->getContent());
    expect($image->width())->toBe(100)->and($image->height())->toBe(100);
});

it('accepts the format in any letter case and the asset own extension', function () {
    $asset = customDownloadImageAsset($this->disk);

    $this->get(customDownloadUrl($asset, 'format=PNG'))
        ->assertOk()
        ->assertHeader('Content-Type', 'image/png');

    $this->get(customDownloadUrl($asset, 'format='.$asset->extension.'&width=50&height=50'))
        ->assertOk()
        ->assertHeader('Content-Type', 'image/png');
});

it('does not leave the converted file in the temp directory', function () {
    $asset = customDownloadImageAsset($this->disk);
    $tempFile = sys_get_temp_dir().DIRECTORY_SEPARATOR.pathinfo($asset->file_name, PATHINFO_FILENAME).'.webp';

    $this->get(customDownloadUrl($asset, 'format=webp&width=50&height=50'))->assertOk();

    expect(file_exists($tempFile))->toBeFalse();
});

it('follows the existing image edit size limit from the env config', function () {
    config(['dam.image_edit.max_dimension' => 500]);
    $asset = customDownloadImageAsset($this->disk);

    $this->get(customDownloadUrl($asset, 'width=500'))->assertOk();

    $this->get(customDownloadUrl($asset, 'width=501'))
        ->assertUnprocessable()
        ->assertJsonStructure(['errors' => ['width']]);
});

it('answers a check request with no content once the size and format pass', function () {
    $asset = customDownloadImageAsset($this->disk);

    $this->get(customDownloadUrl($asset, 'format=jpg&width=100&check=1'))->assertNoContent();

    $this->get(customDownloadUrl($asset, 'width=999999&check=1'))
        ->assertUnprocessable()
        ->assertJsonStructure(['errors' => ['width']]);
});

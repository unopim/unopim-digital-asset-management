<?php

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Webkul\DAM\Models\Asset;
use Webkul\DAM\Models\Directory;

beforeEach(function () {
    $this->loginAsAdmin();
    Storage::fake(Directory::getAssetDisk());
});

it('rejects a non-integer asset id without sending it to the database', function (string $method, string $route, string $field, string $suffix) {
    $assetId = Asset::factory()->create()->id.$suffix;
    $headers = str_starts_with($route, 'admin.api.') ? $this->getAuthenticationHeaders() : [];

    $leaked = [];
    DB::listen(function ($query) use (&$leaked, $assetId) {
        if (in_array($assetId, $query->bindings, true)) {
            $leaked[] = $query->sql;
        }
    });

    $this->withHeaders($headers)->json($method, route($route), [
        'file'      => UploadedFile::fake()->create('test.txt', 1),
        'file_name' => 'test.txt',
        'tag'       => 'sample',
        $field      => $assetId,
    ])
        ->assertStatus(422)
        ->assertJsonValidationErrors([$field]);

    expect($leaked)->toBe([]);
})->with([
    'admin re-upload'  => ['POST', 'admin.dam.assets.re_upload', 'asset_id'],
    'admin rename'     => ['POST', 'admin.dam.assets.rename', 'id'],
    'admin add tag'    => ['POST', 'admin.dam.assets.tag', 'asset_id'],
    'admin remove tag' => ['POST', 'admin.dam.assets.remove-tag', 'asset_id'],
    'api re-upload'    => ['POST', 'admin.api.dam.assets.reUpload', 'asset_id'],
    'api add tag'      => ['POST', 'admin.api.dam.tag.add', 'asset_id'],
    'api remove tag'   => ['DELETE', 'admin.api.dam.tag.delete', 'asset_id'],
])->with([
    'numeric prefix' => ['abc'],
    'decimal'        => ['.5'],
]);

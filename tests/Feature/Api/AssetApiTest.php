<?php

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Webkul\DAM\Jobs\TagAssetWithAi;
use Webkul\DAM\Models\Asset;
use Webkul\DAM\Models\AssetResourceMapping;
use Webkul\DAM\Models\Directory;
use Webkul\DAM\Models\Tag;
use Webkul\DAM\Services\DirectoryPermissionService;
use Webkul\DAM\Services\MetadataExtractionService;
use Webkul\MagicAI\Models\MagicAIPlatform;
use Webkul\User\Models\Admin;
use Webkul\User\Models\Role;

beforeEach(function () {
    Storage::fake(Directory::getAssetDisk());
    $this->headers = $this->getAuthenticationHeaders();
});

it('lists assets via the api index endpoint', function () {
    Asset::factory()->count(2)->create();

    $response = $this->withHeaders($this->headers)
        ->getJson(route('admin.api.dam.assets.index'));

    $response->assertOk();
});

it('shows an asset via the api show endpoint', function () {
    $asset = Asset::factory()->create();

    $response = $this->withHeaders($this->headers)
        ->getJson(route('admin.api.dam.assets.show', $asset->id));

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.asset.id', $asset->id);
});

it('returns 404 when showing a non-existent asset via api', function () {
    $this->withHeaders($this->headers)
        ->getJson(route('admin.api.dam.assets.show', 999999))
        ->assertStatus(404)
        ->assertJsonPath('success', false);
});

it('returns edit payload for an asset via api', function () {
    $asset = Asset::factory()->create();

    $response = $this->withHeaders($this->headers)
        ->getJson(route('admin.api.dam.assets.edit', $asset->id));

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.asset.id', $asset->id);
});

it('returns 404 when editing a non-existent asset via api', function () {
    $this->withHeaders($this->headers)
        ->getJson(route('admin.api.dam.assets.edit', 999999))
        ->assertStatus(404);
});

it('rejects a put to the read-only edit endpoint instead of reporting a save that never happens', function () {
    $asset = Asset::factory()->create(['file_name' => 'original.png']);

    $this->withHeaders($this->headers)
        ->putJson(route('admin.api.dam.assets.edit', $asset->id), ['file_name' => 'renamed.png'])
        ->assertStatus(405);

    expect($asset->fresh()->file_name)->toBe('original.png');
});

it('updates an asset via the api update endpoint', function () {
    $asset = Asset::factory()->create();

    $response = $this->withHeaders($this->headers)
        ->putJson(route('admin.api.dam.assets.update', $asset->id), [
            'file_name' => 'renamed.png',
        ]);

    $response->assertOk()
        ->assertJsonPath('success', true);

    $this->assertDatabaseHas($this->getFullTableName(Asset::class), [
        'id'        => $asset->id,
        'file_name' => 'renamed.png',
    ]);
});

it('changes nothing when an update contains an unknown tag via api', function () {
    $asset = Asset::factory()->create(['file_name' => 'original.png']);
    $tag = Tag::firstOrCreate(['name' => 'keep-me']);
    $asset->tags()->attach($tag);

    $this->withHeaders($this->headers)
        ->putJson(route('admin.api.dam.assets.update', $asset->id), [
            'file_name' => 'qa-partial.png',
            'tags'      => [99999999],
        ])
        ->assertStatus(400)
        ->assertJsonPath('success', false);

    expect($asset->fresh()->file_name)->toBe('original.png')
        ->and($asset->tags()->pluck('dam_tags.id')->all())->toBe([$tag->id]);
});

it('updates the file name and tags together via api', function () {
    $asset = Asset::factory()->create(['file_name' => 'original.png']);
    $tag = Tag::firstOrCreate(['name' => 'new-tag']);

    $this->withHeaders($this->headers)
        ->putJson(route('admin.api.dam.assets.update', $asset->id), [
            'file_name' => 'renamed.png',
            'tags'      => [$tag->id],
        ])
        ->assertOk();

    expect($asset->fresh()->file_name)->toBe('renamed.png')
        ->and($asset->tags()->pluck('dam_tags.id')->all())->toBe([$tag->id]);
});

it('returns 404 when updating a non-existent asset via api', function () {
    $this->withHeaders($this->headers)
        ->putJson(route('admin.api.dam.assets.update', 999999), ['file_name' => 'x.png'])
        ->assertStatus(404);
});

it('uploads an asset via the api upload endpoint', function () {
    $disk = Directory::getAssetDisk();
    Storage::disk($disk)->makeDirectory('assets/New');

    $directory = Directory::factory()->create(['name' => 'New', 'parent_id' => null]);

    $file = UploadedFile::fake()->image('api-upload.png', 200, 200);

    $response = $this->withHeaders($this->headers)
        ->post(route('admin.api.dam.assets.upload'), [
            'files'        => [$file],
            'directory_id' => $directory->id,
        ]);

    $response->assertStatus(201)->assertJsonPath('success', true);
});

it('validates directory_id on api upload', function () {
    $response = $this->withHeaders($this->headers)
        ->postJson(route('admin.api.dam.assets.upload'), []);

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['directory_id']);
});

it('dispatches AI tagging for an eligible image upload via the api', function () {
    Queue::fake();
    config(['dam.ai_tagging.enabled' => true]);
    MagicAIPlatform::create([
        'label'   => 'Test OpenAI', 'provider' => 'openai', 'api_url' => 'https://api.openai.com/v1',
        'api_key' => 'test-key', 'models' => 'gpt-4o', 'extras' => [], 'is_default' => true, 'status' => true,
    ]);

    $disk = Directory::getAssetDisk();
    Storage::disk($disk)->makeDirectory('assets/AiTagApi');
    $directory = Directory::factory()->create(['name' => 'AiTagApi', 'parent_id' => null]);

    $file = UploadedFile::fake()->image('api-tag.png', 200, 200);

    $response = $this->withHeaders($this->headers)
        ->post(route('admin.api.dam.assets.upload'), [
            'files'        => [$file],
            'directory_id' => $directory->id,
        ]);

    $response->assertStatus(201);

    $assetId = $response->json('files.0.id');

    Queue::assertPushed(TagAssetWithAi::class, function (TagAssetWithAi $job) use ($assetId) {
        return (fn () => $this->assetId)->call($job) === $assetId;
    });
});

it('does not dispatch AI tagging via the api when the key lacks the required scopes', function () {
    Queue::fake();
    config(['dam.ai_tagging.enabled' => true]);
    MagicAIPlatform::create([
        'label'   => 'Test OpenAI', 'provider' => 'openai', 'api_url' => 'https://api.openai.com/v1',
        'api_key' => 'test-key', 'models' => 'gpt-4o', 'extras' => [], 'is_default' => true, 'status' => true,
    ]);

    $disk = Directory::getAssetDisk();
    Storage::disk($disk)->makeDirectory('assets/AiTagApiDenied');
    $directory = Directory::factory()->create(['name' => 'AiTagApiDenied', 'parent_id' => null]);

    $headers = $this->getAuthenticationHeaders('custom', ['api.dam.assets.upload', 'api.dam.assets.update']);

    $file = UploadedFile::fake()->image('api-tag-denied.png', 200, 200);

    $this->withHeaders($headers)
        ->post(route('admin.api.dam.assets.upload'), [
            'files'        => [$file],
            'directory_id' => $directory->id,
        ])->assertStatus(201);

    Queue::assertNotPushed(TagAssetWithAi::class);
});

it('dispatches AI tagging on a reupload via the api', function () {
    Queue::fake();
    config(['dam.ai_tagging.enabled' => true]);
    MagicAIPlatform::create([
        'label'   => 'Test OpenAI', 'provider' => 'openai', 'api_url' => 'https://api.openai.com/v1',
        'api_key' => 'test-key', 'models' => 'gpt-4o', 'extras' => [], 'is_default' => true, 'status' => true,
    ]);

    $disk = Directory::getAssetDisk();
    Storage::disk($disk)->makeDirectory('assets/AiTagReupload');
    $directory = Directory::factory()->create(['name' => 'AiTagReupload', 'parent_id' => null]);

    $initialPath = 'assets/AiTagReupload/old.png';
    Storage::disk($disk)->put($initialPath, 'old image bytes');
    $asset = Asset::factory()->create([
        'file_name' => 'old.png', 'mime_type' => 'image/png', 'extension' => 'png',
        'file_type' => 'image', 'path' => $initialPath,
    ]);
    $asset->directories()->attach($directory->id);

    $newFile = UploadedFile::fake()->image('new.png', 100, 100);

    $this->withHeaders($this->headers)
        ->post(route('admin.api.dam.assets.reUpload'), [
            'file'     => $newFile,
            'asset_id' => $asset->id,
        ])->assertStatus(201);

    Queue::assertPushed(TagAssetWithAi::class, function (TagAssetWithAi $job) use ($asset) {
        return (fn () => $this->assetId)->call($job) === $asset->id;
    });
});

it('invalidates cached image renders when reuploading the same filename', function (): void {
    $storage = Storage::disk(Directory::getAssetDisk());
    $directory = Directory::factory()->create(['name' => 'RenderReupload', 'parent_id' => null]);
    $initialPath = 'assets/RenderReupload/photo.png';
    $storage->put($initialPath, 'original image');
    $asset = Asset::factory()->create([
        'file_name' => 'photo.png', 'mime_type' => 'image/png', 'extension' => 'png',
        'file_type' => 'image', 'path' => $initialPath,
    ]);
    $asset->directories()->attach($directory->id);

    $expectedPaths = ['assets/RenderReupload/photo(1).png', $initialPath];

    foreach ($expectedPaths as $expectedPath) {
        $path = $asset->path;
        $cachedPaths = ['thumbnails/'.$path, 'preview/320/'.$path, 'preview/640/'.$path];

        foreach ($cachedPaths as $cachedPath) {
            $storage->put($cachedPath, 'old render');
        }

        if ($expectedPath === $initialPath) {
            $storage->put('thumbnails/'.$initialPath, 'render left by an earlier replacement');
        }

        $this->withHeaders($this->headers)
            ->post(route('admin.api.dam.assets.reUpload'), [
                'file'     => UploadedFile::fake()->image('photo.png', 100, 100),
                'asset_id' => $asset->id,
            ])->assertStatus(201);

        $asset->refresh();
        expect($asset->path)->toBe($expectedPath);
        $storage->assertExists($expectedPath);
        $storage->assertMissing($cachedPaths);
    }

    $storage->assertMissing(['thumbnails/'.$initialPath, 'preview/320/'.$initialPath, 'preview/640/'.$initialPath]);
});

it('deletes an asset via the api destroy endpoint', function () {
    $disk = Directory::getAssetDisk();
    $path = 'assets/Root/api-destroy.png';
    Storage::disk($disk)->put($path, 'x');

    $asset = Asset::factory()->create(['path' => $path]);

    $this->withHeaders($this->headers)
        ->deleteJson(route('admin.api.dam.assets.destroy', $asset->id))
        ->assertOk()
        ->assertJsonPath('success', true);

    $this->assertDatabaseMissing($this->getFullTableName(Asset::class), ['id' => $asset->id]);
});

it('returns 404 when destroying a non-existent asset via api', function () {
    $this->withHeaders($this->headers)
        ->deleteJson(route('admin.api.dam.assets.destroy', 999999))
        ->assertStatus(404);
});

it('returns 409 when destroying an asset linked to a product via api', function () {
    $asset = Asset::factory()->create();

    AssetResourceMapping::create([
        'type'          => 'product',
        'related_field' => 'image',
        'dam_asset_id'  => $asset->id,
    ]);

    $this->withHeaders($this->headers)
        ->deleteJson(route('admin.api.dam.assets.destroy', $asset->id))
        ->assertStatus(409)
        ->assertJsonPath('success', false)
        ->assertJsonPath('message', trans('dam::app.admin.dam.asset.delete-failed-due-to-attached-resources', [
            'assets' => $asset->file_name,
        ]));

    $this->assertDatabaseHas($this->getFullTableName(Asset::class), ['id' => $asset->id]);
});

it('returns 404 when downloading a missing asset via api', function () {
    $this->withHeaders($this->headers)
        ->getJson(route('admin.api.dam.assets.download', 999999))
        ->assertStatus(404);
});

it('returns a temporary signed download_url for non-s3 disks', function () {
    $disk = Directory::getAssetDisk();
    $path = 'assets/Root/download-url.png';
    Storage::disk($disk)->put($path, 'binary-bytes');

    $asset = Asset::factory()->create([
        'file_name' => 'download-url.png',
        'path'      => $path,
    ]);

    $response = $this->withHeaders($this->headers)
        ->getJson(route('admin.api.dam.assets.download', $asset->id));

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonStructure(['data' => ['download_url']]);

    $downloadUrl = $response->json('data.download_url');

    expect($downloadUrl)
        ->toContain('signature=')
        ->toContain('expires=')
        ->toContain('signUrlDownload/'.$asset->id);
});

it('returns a 404 when the stored file is missing for download', function () {
    $asset = Asset::factory()->create(['path' => 'assets/Root/missing.png']);

    $this->withHeaders($this->headers)
        ->getJson(route('admin.api.dam.assets.download', $asset->id))
        ->assertStatus(404)
        ->assertJsonPath('success', false);
});

it('streams the file via the signed download URL without bearer auth', function () {
    $disk = Directory::getAssetDisk();
    $path = 'assets/Root/signed-stream.png';
    Storage::disk($disk)->put($path, 'binary-bytes');

    $asset = Asset::factory()->create([
        'file_name' => 'signed-stream.png',
        'path'      => $path,
    ]);

    $signedUrl = URL::temporarySignedRoute(
        'admin.api.dam.assets.private.download',
        now()->addMinutes(10),
        ['id' => $asset->id]
    );

    $relative = parse_url($signedUrl, PHP_URL_PATH).'?'.parse_url($signedUrl, PHP_URL_QUERY);

    $response = $this->get($relative);

    $response->assertOk();
    expect($response->headers->get('content-disposition'))->toContain('signed-stream.png');
});

it('rejects the signed download URL when signature is invalid', function () {
    $asset = Asset::factory()->create(['path' => 'assets/Root/x.png']);

    Storage::disk(Directory::getAssetDisk())->put($asset->path, 'x');

    $this->get(route('admin.api.dam.assets.private.download', $asset->id).'?expires=9999999999&signature=deadbeef')
        ->assertForbidden();
});

it('rejects the signed-url download route without a valid signature', function () {
    $disk = Directory::getAssetDisk();
    $path = 'assets/Root/download.png';
    Storage::disk($disk)->put($path, 'content');

    $asset = Asset::factory()->create(['path' => $path]);

    $this->get(route('admin.api.dam.assets.private.download', $asset->id))
        ->assertForbidden();
});

it('extracts and stores audio cover art when uploading audio via the api', function () {
    $disk = Directory::getAssetDisk();
    Storage::disk($disk)->makeDirectory('assets/AudioApi');

    $directory = Directory::factory()->create(['name' => 'AudioApi', 'parent_id' => null]);

    $mock = Mockery::mock(MetadataExtractionService::class);
    $mock->shouldReceive('extractMetadata')->andReturn(['Title' => 'Sample Track']);
    $mock->shouldReceive('extractCoverArtData')->andReturn('fake-binary-cover-bytes');
    $mock->shouldReceive('storeCoverArt')
        ->andReturnUsing(function ($data, $assetId, $diskName) {
            return 'covers/'.$assetId.'.jpg';
        });
    app()->instance(MetadataExtractionService::class, $mock);

    $file = UploadedFile::fake()->create('cover-track.mp3', 100, 'audio/mpeg');

    $response = $this->withHeaders($this->headers)
        ->post(route('admin.api.dam.assets.upload'), [
            'files'        => [$file],
            'directory_id' => $directory->id,
        ]);

    $response->assertStatus(201)->assertJsonPath('success', true);

    $assetId = $response->json('files.0.id');
    $asset = Asset::find($assetId);

    expect($asset->meta_data)->toHaveKey('cover_art_path')
        ->and($asset->meta_data['cover_art_path'])->toBe('covers/'.$asset->id.'.jpg');
});

it('does not attach cover art when uploading non-audio files via the api', function () {
    $disk = Directory::getAssetDisk();
    Storage::disk($disk)->makeDirectory('assets/ImageApi');

    $directory = Directory::factory()->create(['name' => 'ImageApi', 'parent_id' => null]);

    $mock = Mockery::mock(MetadataExtractionService::class);
    $mock->shouldReceive('extractMetadata')->andReturn(['Width' => 200]);
    $mock->shouldNotReceive('extractCoverArtData');
    $mock->shouldNotReceive('storeCoverArt');
    app()->instance(MetadataExtractionService::class, $mock);

    $file = UploadedFile::fake()->image('image.png', 200, 200);

    $this->withHeaders($this->headers)
        ->post(route('admin.api.dam.assets.upload'), [
            'files'        => [$file],
            'directory_id' => $directory->id,
        ])->assertStatus(201);
});

it('extracts and stores audio cover art when reuploading audio via the api', function () {
    $disk = Directory::getAssetDisk();
    Storage::disk($disk)->makeDirectory('assets/AudioReup');

    $directory = Directory::factory()->create(['name' => 'AudioReup', 'parent_id' => null]);

    $initialPath = 'assets/AudioReup/old.mp3';
    Storage::disk($disk)->put($initialPath, 'old audio bytes');
    $asset = Asset::factory()->create([
        'file_name' => 'old.mp3',
        'mime_type' => 'audio/mpeg',
        'extension' => 'mp3',
        'path'      => $initialPath,
    ]);
    $asset->directories()->attach($directory->id);

    $mock = Mockery::mock(MetadataExtractionService::class);
    $mock->shouldReceive('extractMetadata')->andReturn(['Title' => 'Updated Track']);
    $mock->shouldReceive('extractCoverArtData')->andReturn('fake-binary-cover-bytes');
    $mock->shouldReceive('storeCoverArt')
        ->andReturnUsing(function ($data, $assetId, $diskName) {
            return 'covers/'.$assetId.'.jpg';
        });
    app()->instance(MetadataExtractionService::class, $mock);

    $newFile = UploadedFile::fake()->create('new-track.mp3', 100, 'audio/mpeg');

    $response = $this->withHeaders($this->headers)
        ->post(route('admin.api.dam.assets.reUpload'), [
            'file'     => $newFile,
            'asset_id' => $asset->id,
        ]);

    $response->assertStatus(201)->assertJsonPath('success', true);

    $asset->refresh();

    expect($asset->meta_data)->toHaveKey('cover_art_path')
        ->and($asset->meta_data['cover_art_path'])->toBe('covers/'.$asset->id.'.jpg');
});

it('only lists assets from granted directories for a custom-role api user', function () {

    $grantedDir = Directory::factory()->create();
    $grantedAsset = Asset::factory()->create();
    $grantedAsset->directories()->attach($grantedDir->id);

    $deniedDir = Directory::factory()->create();
    $deniedAsset = Asset::factory()->create();
    $deniedAsset->directories()->attach($deniedDir->id);

    $role = Role::factory()->create(['permission_type' => 'custom', 'permissions' => ['dam.assets.index']]);
    DB::table('dam_directory_role')->insert([
        'directory_id' => $grantedDir->id,
        'role_id'      => $role->id,
        'created_at'   => now(),
        'updated_at'   => now(),
    ]);
    $headers = $this->getAuthenticationHeaders();

    $admin = Admin::latest('id')->first();
    $admin->update(['role_id' => $role->id]);
    app(DirectoryPermissionService::class)->flush();

    $response = $this->withHeaders($headers)
        ->getJson(route('admin.api.dam.assets.index'));

    $response->assertOk();
    $ids = collect($response->json('data'))->pluck('id')->toArray();
    expect($ids)->toContain($grantedAsset->id);
    expect($ids)->not->toContain($deniedAsset->id);
});

function makeCustomAssetApiHeaders(Directory $grantedDir): array
{
    $role = Role::factory()->create(['permission_type' => 'custom', 'permissions' => []]);
    DB::table('dam_directory_role')->insert([
        'directory_id' => $grantedDir->id,
        'role_id'      => $role->id,
        'created_at'   => now(),
        'updated_at'   => now(),
    ]);
    $headers = test()->getAuthenticationHeaders();
    Admin::latest('id')->first()->update(['role_id' => $role->id]);
    app(DirectoryPermissionService::class)->flush();

    return $headers;
}

it('returns 403 when showing an asset in a denied directory via api', function () {
    $denied = Directory::factory()->create();
    $asset = Asset::factory()->create();
    $asset->directories()->attach($denied->id);
    $granted = Directory::factory()->create();
    $headers = makeCustomAssetApiHeaders($granted);

    $this->withHeaders($headers)
        ->getJson(route('admin.api.dam.assets.show', $asset->id))
        ->assertStatus(403);
});

it('returns 403 when editing an asset in a denied directory via api', function () {
    $denied = Directory::factory()->create();
    $asset = Asset::factory()->create();
    $asset->directories()->attach($denied->id);
    $granted = Directory::factory()->create();
    $headers = makeCustomAssetApiHeaders($granted);

    $this->withHeaders($headers)
        ->getJson(route('admin.api.dam.assets.edit', $asset->id))
        ->assertStatus(403);
});

it('returns 403 when updating an asset in a denied directory via api', function () {
    $denied = Directory::factory()->create();
    $asset = Asset::factory()->create();
    $asset->directories()->attach($denied->id);
    $granted = Directory::factory()->create();
    $headers = makeCustomAssetApiHeaders($granted);

    $this->withHeaders($headers)
        ->putJson(route('admin.api.dam.assets.update', $asset->id), ['file_name' => 'x.png'])
        ->assertStatus(403);
});

it('returns 403 when destroying an asset in a denied directory via api', function () {
    $denied = Directory::factory()->create();
    $asset = Asset::factory()->create();
    $asset->directories()->attach($denied->id);
    $granted = Directory::factory()->create();
    $headers = makeCustomAssetApiHeaders($granted);

    $this->withHeaders($headers)
        ->deleteJson(route('admin.api.dam.assets.destroy', $asset->id))
        ->assertStatus(403);
});

it('returns 403 when downloading an asset in a denied directory via api', function () {
    Storage::fake(Directory::getAssetDisk());
    $denied = Directory::factory()->create();
    $asset = Asset::factory()->create(['path' => 'assets/test.jpg']);
    $asset->directories()->attach($denied->id);
    Storage::disk(Directory::getAssetDisk())->put('assets/test.jpg', 'content');
    $granted = Directory::factory()->create();
    $headers = makeCustomAssetApiHeaders($granted);

    $this->withHeaders($headers)
        ->getJson(route('admin.api.dam.assets.download', $asset->id))
        ->assertStatus(403);
});

it('returns 403 when uploading to a denied directory via api', function () {
    Storage::fake(Directory::getAssetDisk());
    $denied = Directory::factory()->create();
    $granted = Directory::factory()->create();
    $headers = makeCustomAssetApiHeaders($granted);

    $this->withHeaders($headers)
        ->postJson(route('admin.api.dam.assets.upload'), [
            'directory_id' => $denied->id,
            'files'        => [UploadedFile::fake()->image('test.jpg')],
        ])
        ->assertStatus(403);
});

it('skips cover art on reupload when the new file is not audio', function () {
    $disk = Directory::getAssetDisk();
    Storage::disk($disk)->makeDirectory('assets/MixedReup');

    $directory = Directory::factory()->create(['name' => 'MixedReup', 'parent_id' => null]);

    $initialPath = 'assets/MixedReup/old.png';
    Storage::disk($disk)->put($initialPath, 'old image bytes');
    $asset = Asset::factory()->create([
        'file_name' => 'old.png',
        'mime_type' => 'image/png',
        'extension' => 'png',
        'path'      => $initialPath,
    ]);
    $asset->directories()->attach($directory->id);

    $mock = Mockery::mock(MetadataExtractionService::class);
    $mock->shouldReceive('extractMetadata')->andReturn(['Width' => 100]);
    $mock->shouldNotReceive('extractCoverArtData');
    $mock->shouldNotReceive('storeCoverArt');
    app()->instance(MetadataExtractionService::class, $mock);

    $newFile = UploadedFile::fake()->image('new.png', 100, 100);

    $this->withHeaders($this->headers)
        ->post(route('admin.api.dam.assets.reUpload'), [
            'file'     => $newFile,
            'asset_id' => $asset->id,
        ])->assertStatus(201);
});

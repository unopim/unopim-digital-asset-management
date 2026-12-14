<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Webkul\DAM\Helpers\DashboardStats;
use Webkul\DAM\Models\Asset;
use Webkul\DAM\Models\Share;
use Webkul\DAM\Models\Tag;

beforeEach(function () {
    $this->damResetAssetTables();
    DB::table('dam_shares')->delete();
    DashboardStats::invalidate();
    $this->loginAsAdmin();
});

it('draws assets by type as a pie using the dashboard chart palette', function () {
    foreach (['image', 'image', 'image', 'document'] as $i => $type) {
        Asset::factory()->create(['file_type' => $type, 'file_name' => "dash-$i.bin", 'path' => "assets/Root/dash-$i.bin"]);
    }

    $html = view('dam::dashboard.stats')->render();

    expect($html)->toContain('d="M 80.000 12.000 A 68 68 0 1 1 12.000 80.000"')
        ->and($html)->toContain('d="M 12.000 80.000 A 68 68 0 0 1 80.000 12.000"')
        ->and($html)->toContain('stroke: var(--chart-1);')
        ->and($html)->toContain('stroke: var(--chart-4);')
        ->and($html)->toContain('75%')
        ->and($html)->toContain('25%')
        ->and($html)->not->toContain('--c-primary-');

    foreach ([1, 2, 3, 4] as $slot) {
        expect($html)->toContain("background-color: var(--chart-$slot)");
    }
});

it('names the asset type in a tooltip for every slice that has assets', function () {
    foreach (['image', 'image', 'image', 'document'] as $i => $type) {
        Asset::factory()->create(['file_type' => $type, 'file_name' => "tip-$i.bin", 'path' => "assets/Root/tip-$i.bin", 'file_size' => 1024]);
    }

    $html = view('dam::dashboard.stats')->render();

    foreach (['image' => '3', 'document' => '1'] as $type => $count) {
        $label = preg_quote(trans("dam::app.dashboard.types.$type"), '/');

        expect($html)->toContain('data-asset-type="'.$type.'"')
            ->and($html)->toMatch('/data-asset-type-tooltip="'.$type.'".*?'.$label.'\\s*<\\/span>\\s*<span[^>]*>\\s*'.$count.' ·/s');
    }

    foreach (['video', 'audio'] as $type) {
        expect($html)->not->toContain('data-asset-type="'.$type.'"')
            ->and($html)->not->toContain('data-asset-type-tooltip="'.$type.'"');
    }
});

it('shows a muted empty pie when there are no assets', function () {
    $html = view('dam::dashboard.stats')->render();

    expect($html)->toContain('stroke: var(--chart-muted);')
        ->and($html)->not->toContain('data-asset-type=')
        ->and($html)->toContain(trans('dam::app.dashboard.health.empty'));
});

it('reports unused, linked, untagged assets and active share links', function () {
    $linked = Asset::factory()->create(['file_name' => 'linked.jpg', 'path' => 'assets/Root/linked.jpg', 'file_size' => 100]);
    $unusedA = Asset::factory()->create(['file_name' => 'unused-a.jpg', 'path' => 'assets/Root/unused-a.jpg', 'file_size' => 1024]);
    Asset::factory()->create(['file_name' => 'unused-b.jpg', 'path' => 'assets/Root/unused-b.jpg', 'file_size' => 1024]);

    DB::table('dam_asset_resource_mappings')->insert([
        'type' => 'product', 'related_field' => 'image', 'dam_asset_id' => $linked->id, 'created_at' => now(), 'updated_at' => now(),
    ]);

    $tagId = DB::table('dam_tags')->insertGetId(['name' => 'summer', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('dam_asset_tag')->insert(['asset_id' => $unusedA->id, 'tag_id' => $tagId, 'created_at' => now(), 'updated_at' => now()]);

    $share = fn (array $attributes) => DB::table('dam_shares')->insert($attributes + [
        'token' => Str::random(40), 'share_type' => 'asset', 'target_id' => $linked->id, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $share(['expires_at' => null]);
    $share(['expires_at' => now()->addDay()]);
    $share(['expires_at' => now()->subDay()]);
    $share(['revoked_at' => now()]);

    expect(app(DashboardStats::class)->all()['health'])->toBe([
        'unused'        => 2,
        'linked'        => 1,
        'untagged'      => 2,
        'active_shares' => 2,
    ]);

    $html = view('dam::dashboard.stats')->render();

    expect($html)->toContain('33%')
        ->and($html)->toContain(trans('dam::app.dashboard.health.catalog-usage-detail', ['used' => 1, 'total' => 3]))
        ->and($html)->toContain(trans('dam::app.dashboard.health.unused-detail'))
        ->and($html)->toContain(trans('dam::app.dashboard.health.untagged-detail'))
        ->and($html)->toContain(trans('dam::app.dashboard.health.active-shares-detail'))
        ->and($html)->not->toContain('linked.jpg');
});

it('shows reassuring states when nothing needs attention', function () {
    $asset = Asset::factory()->create(['file_name' => 'used.jpg', 'path' => 'assets/Root/used.jpg']);

    DB::table('dam_asset_resource_mappings')->insert([
        'type' => 'product', 'related_field' => 'image', 'dam_asset_id' => $asset->id, 'created_at' => now(), 'updated_at' => now(),
    ]);

    $tagId = DB::table('dam_tags')->insertGetId(['name' => 'hero', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('dam_asset_tag')->insert(['asset_id' => $asset->id, 'tag_id' => $tagId, 'created_at' => now(), 'updated_at' => now()]);

    $html = view('dam::dashboard.stats')->render();

    expect($html)->toContain('100%')
        ->and($html)->toContain(trans('dam::app.dashboard.health.unused-none'))
        ->and($html)->toContain(trans('dam::app.dashboard.health.untagged-none'))
        ->and($html)->toContain(trans('dam::app.dashboard.health.active-shares-none'));
});

it('refreshes the cached dashboard numbers as soon as tags, shares and assets change', function () {
    $stats = fn () => app(DashboardStats::class)->all();

    $asset = Asset::factory()->create(['file_name' => 'fresh.jpg', 'path' => 'assets/Root/fresh.jpg']);
    $tag = Tag::create(['name' => 'fresh-tag']);
    $asset->tags()->attach($tag->id);
    DashboardStats::invalidate();

    expect($stats()['health']['untagged'])->toBe(0);

    $this->postJson(route('admin.dam.assets.remove-tag'), ['tag' => 'fresh-tag', 'asset_id' => $asset->id])
        ->assertStatus(201);

    expect($stats()['health']['untagged'])->toBe(1);

    $this->post(route('admin.dam.shared-links.store'), ['share_type' => Share::TYPE_ASSET, 'target_id' => $asset->id, 'expiry_days' => 7])
        ->assertOk();

    expect($stats()['health']['active_shares'])->toBe(1);

    $this->patch(route('admin.dam.shared-links.revoke', Share::first()->id))->assertOk();

    expect($stats()['health']['active_shares'])->toBe(0);

    Asset::factory()->create(['file_type' => 'video', 'file_name' => 'clip.mp4', 'path' => 'assets/Root/clip.mp4']);

    expect($stats()['totals']['assets'])->toBe(2)
        ->and(collect($stats()['types'])->firstWhere('type', 'video')['count'])->toBe(1);
});

it('does not re-cache old numbers when the dashboard loads while an import row is still in its transaction', function () {
    $stats = fn () => app(DashboardStats::class)->all();

    expect($stats()['totals']['assets'])->toBe(0);

    DB::transaction(function () use ($stats) {
        Asset::factory()->create(['file_name' => 'imported.jpg', 'path' => 'assets/Root/imported.jpg', 'file_size' => 5 * 1024 * 1024]);

        $stats();
    });

    expect($stats()['totals']['assets'])->toBe(1)
        ->and($stats()['totals']['storage'])->toBe(5 * 1024 * 1024);
});

it('shows assets added in the last 30 days and untagged assets on the overview cards', function () {
    $make = fn (int $daysAgo, int $i) => Asset::factory()->create([
        'file_name'  => "growth-$i.jpg",
        'path'       => "assets/Root/growth-$i.jpg",
        'created_at' => now()->subDays($daysAgo),
    ]);

    $recent = collect([1, 5, 10])->map($make);
    $make(40, 10);
    $make(90, 11);

    $tag = Tag::create(['name' => 'card-tag']);
    $recent->each(fn ($asset) => $asset->tags()->attach($tag->id));
    DashboardStats::invalidate();

    expect(app(DashboardStats::class)->all()['totals']['added_30d'])->toBe(3);

    $html = view('dam::dashboard.cards')->render();

    expect($html)->toContain(trans('dam::app.dashboard.added-recently'))
        ->and($html)->toContain(trans('dam::app.dashboard.untagged-assets'))
        ->and($html)->toMatch('/'.preg_quote(trans('dam::app.dashboard.added-recently'), '/').'\\s*<\\/p>\\s*<p[^>]*>\\s*3\\s*</')
        ->and($html)->toMatch('/'.preg_quote(trans('dam::app.dashboard.untagged-assets'), '/').'\\s*<\\/p>\\s*<p[^>]*>\\s*2\\s*</')
        ->and($html)->not->toContain('previous 30 days')
        ->and($html)->not->toContain('Share Link Reach');
});

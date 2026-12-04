<?php

use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Webkul\DAM\Models\Asset;

/**
 * Every admin DAM route that takes a numeric id, as [method, uri] pairs.
 * Read from the router so a new route is covered without editing this test.
 */
function adminDamIdRoutes(): array
{
    $routes = [];

    foreach (Route::getRoutes() as $route) {
        /** @var RoutingRoute $route */
        if (! str_starts_with((string) $route->getName(), 'admin.dam.')) {
            continue;
        }

        if (! preg_match('/\{(id|asset_id|assetId|targetId)\}/', $route->uri())) {
            continue;
        }

        $method = collect($route->methods())->reject(fn ($m) => $m === 'HEAD')->first();

        $routes[] = [$method, $route->uri()];
    }

    return $routes;
}

beforeEach(function () {
    $this->loginAsAdmin();
});

it('covers the admin DAM id routes', function () {
    expect(count(adminDamIdRoutes()))->toBeGreaterThan(30);
});

it('returns 404 without querying the database for a non-numeric or oversized id', function (string $badId) {
    $rawBindings = [];

    DB::listen(function ($query) use ($badId, &$rawBindings) {
        if (in_array($badId, $query->bindings, true)) {
            $rawBindings[] = $query->sql;
        }
    });

    foreach (adminDamIdRoutes() as [$method, $uri]) {
        $url = '/'.preg_replace('/\{(id|asset_id|assetId|targetId)\}/', $badId, $uri);
        $url = str_replace('{type}', 'asset', $url);
        $rawBindings = [];

        $response = $this->json($method, $url);

        expect($response->status())->toBe(404, "$method $url returned {$response->status()}")
            ->and($rawBindings)->toBe([], "$method $url sent the raw id to the database");
    }
})->with([
    'non-numeric' => 'abc',
    'over 64-bit' => '99999999999999999999',
]);

it('still resolves a normal id on the show route', function () {
    $asset = Asset::factory()->create();

    $this->getJson(route('admin.dam.assets.show', $asset->id))->assertOk();
});

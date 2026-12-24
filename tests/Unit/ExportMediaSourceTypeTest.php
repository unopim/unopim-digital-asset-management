<?php

use Illuminate\Support\ServiceProvider;
use Webkul\DAM\Helpers\Exporters\Concerns\CopiesDamMedia;

function mediaSourceExporter(): object
{
    return new class
    {
        use CopiesDamMedia;

        public function asUrls(array $filters): bool
        {
            return $this->exportsMediaAsUrls($filters);
        }
    };
}

function withPublicUrlProvider(bool $loaded, Closure $callback): mixed
{
    $app = app();
    $providerClass = 'Webkul\PublicUrl\Providers\PublicUrlServiceProvider';

    $original = Closure::bind(fn () => $this->serviceProviders, $app, $app::class)();

    $providers = array_filter($original, fn (ServiceProvider $provider) => ! $provider instanceof $providerClass);

    if ($loaded && class_exists($providerClass)) {
        $providers[$providerClass] = new $providerClass($app);
    }

    Closure::bind(fn () => $this->serviceProviders = $providers, $app, $app::class)();

    try {
        return $callback();
    } finally {
        Closure::bind(fn () => $this->serviceProviders = $original, $app, $app::class)();
    }
}

it('exports media in the bundle for a job saved with the url source once Public URL is gone', function () {
    $asUrls = withPublicUrlProvider(false, fn () => mediaSourceExporter()->asUrls(['media_source_type' => 'url']));

    expect($asUrls)->toBeFalse();
});

it('keeps the url source while Public URL is installed', function () {
    if (! class_exists('Webkul\PublicUrl\Providers\PublicUrlServiceProvider')) {
        $this->markTestSkipped('Public URL module is not installed.');
    }

    $asUrls = withPublicUrlProvider(true, fn () => mediaSourceExporter()->asUrls(['media_source_type' => 'url']));

    expect($asUrls)->toBeTrue();
});

it('exports media in the bundle when no url source is chosen', function (array $filters) {
    expect(mediaSourceExporter()->asUrls($filters))->toBeFalse();
})->with([
    'no source'  => [[]],
    'zip source' => [['media_source_type' => 'zip']],
]);

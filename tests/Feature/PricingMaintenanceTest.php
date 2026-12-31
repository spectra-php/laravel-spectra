<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Spectra\Support\Pricing\PricingFile;
use Spectra\Tests\Fixtures\FakeCatalogs;

/**
 * The maintenance screen's prices card: it shows the bundled catalog, the
 * latest prices read from a URL, the app's own pricing file when it has one, and the cache. Recalculating the
 * stored requests' costs from the card is covered in RecalculateCostsTest.
 */
beforeEach(function (): void {
    Gate::define('viewSpectra', fn ($user = null): true => true);
    Gate::define('manageSpectra', fn ($user = null): true => true);

    $this->bundled = FakeCatalogs::useBundled();
    $this->path = storage_path('framework/testing/pricing-'.uniqid().'.json');

    config(['spectra.costs.catalog.path' => null]);
});

afterEach(function (): void {
    File::delete([$this->path, $this->bundled]);
});

it('shows the bundled catalog, no file of your own and the cache', function (): void {
    $this->getJson('/spectra/api/maintenance/pricing')
        ->assertOk()
        ->assertJsonPath('bundled.exists', true)
        ->assertJsonPath('bundled.generated_at', '2026-11-01T00:00:00+00:00')
        ->assertJsonPath('bundled.models', 4)
        ->assertJsonPath('bundled.providers.openai.models', 3)
        ->assertJsonPath('file', null)
        ->assertJsonPath('cache.enabled', true)
        ->assertJsonPath('cache.store', null);
});

it('shows the latest prices once they were fetched, and why a later fetch failed', function (): void {
    // The copy needs a store that outlives a request, which the suite's array store does not.
    $cache = storage_path('framework/testing/cache-'.uniqid());
    config([
        'cache.default' => 'file',
        'cache.stores.file' => ['driver' => 'file', 'path' => $cache, 'lock_path' => $cache],
        'spectra.costs.catalog.url' => 'https://prices.test/catalog.json',
    ]);
    Http::fakeSequence('prices.test/*')
        ->push(['generated_at' => '2026-12-01T00:00:00+00:00', 'providers' => ['openai' => FakeCatalogs::openaiSection()]])
        ->push('Unavailable', 503);

    $this->getJson('/spectra/api/maintenance/pricing')
        ->assertOk()
        ->assertJsonPath('remote.used', false)
        ->assertJsonPath('remote.fetched_at', null);
    Http::assertNothingSent();

    $this->artisan('spectra:pricing-fetch')->assertSuccessful();
    $this->artisan('spectra:pricing-fetch')->assertFailed();

    $response = $this->getJson('/spectra/api/maintenance/pricing')
        ->assertOk()
        ->assertJsonPath('remote.used', true)
        ->assertJsonPath('remote.models', 3)
        ->assertJsonPath('remote.generated_at', '2026-12-01T00:00:00+00:00');

    expect($response->json('remote.error'))->toContain('503');

    File::deleteDirectory($cache);
});

it('summarises your pricing file', function (): void {
    config(['spectra.costs.catalog.path' => $this->path]);
    (new PricingFile($this->path))->write(['providers' => [
        'openai' => ['currency' => 'USD', 'scraped_at' => '2026-11-05', 'models' => [
            'gpt-x' => ['tiers' => [['tier' => 'standard', 'input_price' => 90, 'output_price' => 400]]],
            'gpt-z' => ['tiers' => [['tier' => 'standard', 'input_price' => 200, 'output_price' => 800]]],
        ]],
    ]]);

    $this->getJson('/spectra/api/maintenance/pricing')
        ->assertOk()
        ->assertJsonPath('file.exists', true)
        ->assertJsonPath('file.error', null)
        ->assertJsonPath('file.models', 2)
        ->assertJsonPath('file.providers.openai', ['scraped_at' => '2026-11-05', 'models' => 2]);
});

it('says when your pricing file is missing', function (): void {
    config(['spectra.costs.catalog.path' => $this->path]);

    $this->getJson('/spectra/api/maintenance/pricing')
        ->assertOk()
        ->assertJsonPath('file.exists', false)
        ->assertJsonPath('file.providers', []);
});

it('says why the file cannot be read', function (): void {
    config(['spectra.costs.catalog.path' => $this->path]);
    File::put($this->path, '{not json');

    expect($this->getJson('/spectra/api/maintenance/pricing')->assertOk()->json('file.error'))->not->toBeNull();
});

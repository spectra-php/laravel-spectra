<?php

declare(strict_types=1);

use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Spectra\Support\Pricing\PricingLookup;
use Spectra\Support\Pricing\RemoteCatalog;
use Spectra\Tests\Fixtures\FakeCatalogs;

/**
 * spectra:pricing-fetch downloads the latest prices now, and a running queue
 * worker picks up prices that were fetched after it started.
 */
beforeEach(function (): void {
    // The copy needs a store that outlives the command, which the suite's array store does not.
    $this->cache = storage_path('framework/testing/cache-'.uniqid());

    config([
        'cache.default' => 'file',
        'cache.stores.file' => ['driver' => 'file', 'path' => $this->cache, 'lock_path' => $this->cache],
        'spectra.costs.catalog' => ['url' => 'https://prices.test/catalog.json', 'ttl' => 86400, 'timeout' => 5, 'store' => null, 'index_cache' => true, 'path' => null],
    ]);

    $this->bundled = FakeCatalogs::useBundled();
    $this->fakeCatalog = fn (string $generatedAt = '2026-12-01T00:00:00+00:00') => Http::fake(['prices.test/*' => Http::response([
        'generated_at' => $generatedAt,
        'providers' => ['openai' => ['currency' => 'USD', 'models' => [
            'gpt-x' => ['tiers' => [['tier' => 'standard', 'input_price' => 120, 'output_price' => 400]]],
        ]]],
    ])]);
    $this->startJob = function (string $connection): void {
        $job = Mockery::mock(Job::class)->shouldIgnoreMissing();
        $job->allows('resolveName')->andReturn('App\Jobs\Summarize');
        event(new JobProcessing($connection, $job));
    };
});

afterEach(function (): void {
    File::delete($this->bundled);
    File::deleteDirectory($this->cache);
});

it('bills with the prices it fetched', function (): void {
    ($this->fakeCatalog)();

    $this->artisan('spectra:pricing-fetch')
        ->expectsOutputToContain('Fetched 1 models')
        ->assertSuccessful();

    expect(resolve(PricingLookup::class)->get('openai', 'gpt-x')['input'])->toBe(120);
});

it('says when the installed version has newer prices', function (): void {
    ($this->fakeCatalog)('2026-10-01T00:00:00+00:00');

    $this->artisan('spectra:pricing-fetch')
        ->expectsOutputToContain('bundled with the package is newer')
        ->assertSuccessful();
});

it('fails when the host is down', function (): void {
    Http::fake(['prices.test/*' => Http::response('Unavailable', 503)]);

    $this->artisan('spectra:pricing-fetch')
        ->expectsOutputToContain('503')
        ->assertFailed();
});

it('keeps the token of a private copy out of what it shows', function (string $error): void {
    config(['spectra.costs.catalog.url' => 'https://user:secret@prices.test/catalog.json?token=secret']);
    Http::fake(['*prices.test/*' => Http::failedConnection($error)]);

    $this->artisan('spectra:pricing-fetch')
        ->expectsOutputToContain('https://prices.test/catalog.json')
        ->doesntExpectOutputToContain('secret')
        ->assertFailed();

    expect(RemoteCatalog::fromConfig()->error())->not->toContain('secret')->not->toContain('user');
})->with([
    'the url as it is configured' => 'cURL error 28: Timed out for https://user:secret@prices.test/catalog.json?token=secret',
    // Guzzle hides the password itself, so its message doesn't hold the URL as it is configured.
    'the url as Guzzle writes it' => 'cURL error 28: Timed out (see https://curl.se/libcurl/c/libcurl-errors.html) for https://user:***@prices.test/catalog.json?token=secret',
]);

it('keeps a password that holds an @ out of what it shows', function (): void {
    config(['spectra.costs.catalog.url' => 'https://user:first@second@prices.test/catalog.json']);
    Http::fake(['*prices.test/*' => Http::failedConnection('cURL error 28: Timed out for https://user:first@second@prices.test/catalog.json')]);

    $this->artisan('spectra:pricing-fetch')
        ->expectsOutputToContain('https://prices.test/catalog.json')
        ->doesntExpectOutputToContain('second')
        ->assertFailed();

    expect(RemoteCatalog::fromConfig())
        ->url()->toBe('https://prices.test/catalog.json')
        ->error()->not->toContain('second');
});

it('fails when the cache store loses the prices once the command ends', function (): void {
    config(['cache.default' => 'array']);
    Http::fake();

    $this->artisan('spectra:pricing-fetch')
        ->expectsOutputToContain('SPECTRA_PRICING_CACHE_STORE')
        ->assertFailed();
    Http::assertNothingSent();
});

it('fails when no url is configured', function (): void {
    config(['spectra.costs.catalog.url' => null]);

    $this->artisan('spectra:pricing-fetch')
        ->expectsOutputToContain('SPECTRA_PRICING_URL is empty')
        ->assertFailed();
});

it('loads the prices again in a worker after an hour', function (): void {
    $loaded = resolve(PricingLookup::class);
    ($this->fakeCatalog)();
    $this->artisan('spectra:pricing-fetch')->assertSuccessful();

    ($this->startJob)('redis');
    expect(resolve(PricingLookup::class))->toBe($loaded);

    $this->travel(61)->minutes();
    ($this->startJob)('redis');
    expect(resolve(PricingLookup::class)->get('openai', 'gpt-x')['input'])->toBe(120);
});

it('loads the prices again before each worker job with a ttl of 0, and not for a sync job', function (): void {
    config(['spectra.costs.catalog.ttl' => 0]);
    $loaded = resolve(PricingLookup::class);
    ($this->fakeCatalog)();
    $this->artisan('spectra:pricing-fetch')->assertSuccessful();

    ($this->startJob)('sync');
    expect(resolve(PricingLookup::class))->toBe($loaded);

    ($this->startJob)('redis');
    expect(resolve(PricingLookup::class)->get('openai', 'gpt-x')['input'])->toBe(120);
});

<?php

declare(strict_types=1);

use Illuminate\Cache\FileStore;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Spectra\Support\Pricing\PricingCatalog;
use Spectra\Support\Pricing\PricingFile;
use Spectra\Support\Pricing\PricingLookup;
use Spectra\Support\Pricing\RemoteCatalog;
use Spectra\Tests\Fixtures\FakeCatalogs;

/**
 * Prices read from `spectra.costs.catalog.url`: a copy kept for a day and
 * refreshed after the response, or the URL asked on every load, and the
 * prices that are used while the host is down.
 */
beforeEach(function (): void {
    // The copy needs a store that outlives a request, which the suite's array store does not.
    $this->cache = storage_path('framework/testing/cache-'.uniqid());

    config([
        'cache.default' => 'file',
        'cache.stores.file' => ['driver' => 'file', 'path' => $this->cache, 'lock_path' => $this->cache],
        'spectra.costs.catalog' => ['url' => 'https://prices.test/catalog.json', 'ttl' => 86400, 'timeout' => 5, 'store' => null, 'index_cache' => true, 'path' => null],
    ]);

    // The bundled catalog is generated on 2026-11-01 and prices gpt-x at 100.
    $this->bundled = FakeCatalogs::useBundled();

    // Nothing is fetched on its own in a test suite, or after the response in a console.
    app()->detectEnvironment(fn (): string => 'production');
    $this->inConsole = fn (bool $value) => (fn (): bool => $this->isRunningInConsole = $value)->call(app());
    ($this->inConsole)(false);

    $this->catalog = fn (int $input, string $generatedAt = '2026-12-01T00:00:00+00:00'): string => json_encode([
        'generated_at' => $generatedAt,
        'providers' => ['openai' => ['currency' => 'USD', 'models' => [
            'gpt-x' => ['tiers' => [['tier' => 'standard', 'input_price' => $input, 'output_price' => 400]]],
        ]]],
    ], JSON_THROW_ON_ERROR);

    $this->price = fn (string $provider = 'openai', string $model = 'gpt-x'): int|float|null => PricingCatalog::lookup()->get($provider, $model)['input'] ?? null;
});

afterEach(function (): void {
    ($this->inConsole)(true);
    app()->detectEnvironment(fn (): string => 'testing');
    File::delete($this->bundled);
    File::deleteDirectory($this->cache);
});

it('prices a web request with the prices it has and fetches the latest after the response', function (): void {
    Http::fake(['prices.test/*' => Http::response(($this->catalog)(120))]);

    expect(($this->price)())->toBe(100);
    Http::assertNothingSent();

    app()->terminate();

    expect(($this->price)())->toBe(120);
    Http::assertSentCount(1);
});

it('fetches first in a queue worker or a command', function (): void {
    ($this->inConsole)(true);
    Http::fake(['prices.test/*' => Http::response(($this->catalog)(120))]);

    expect(($this->price)())->toBe(120);
});

it('asks for a newer catalog only once the copy is a day old', function (): void {
    ($this->inConsole)(true);
    Http::fakeSequence('prices.test/*')->push(($this->catalog)(120))->push(($this->catalog)(130));

    expect(($this->price)())->toBe(120);

    $this->travel(23)->hours();
    expect(($this->price)())->toBe(120);
    Http::assertSentCount(1);

    $this->travel(2)->hours();
    expect(($this->price)())->toBe(130);
});

it('keeps the copy when the host says it has not changed', function (): void {
    ($this->inConsole)(true);
    Http::fakeSequence('prices.test/*')
        ->push(($this->catalog)(120), 200, ['ETag' => '"v1"'])
        ->push('', 304);

    ($this->price)();
    $this->travel(25)->hours();

    expect(($this->price)())->toBe(120);
    Http::assertSent(fn (Request $request) => $request->hasHeader('If-None-Match', '"v1"'));

    // Confirmed, so it is good for another day.
    ($this->price)();
    Http::assertSentCount(2);
});

it('asks the host on every load with a ttl of 0', function (): void {
    config(['spectra.costs.catalog.ttl' => 0]);
    Http::fakeSequence('prices.test/*')->push(($this->catalog)(120))->push(($this->catalog)(130));

    expect(($this->price)())->toBe(120)
        ->and(($this->price)())->toBe(130);
});

it('keeps the copy for a minute with a ttl shorter than that', function (): void {
    ($this->inConsole)(true);
    config(['spectra.costs.catalog.ttl' => 5]);
    Http::fakeSequence('prices.test/*')->push(($this->catalog)(120))->push(($this->catalog)(130));

    ($this->price)();
    $this->travel(30)->seconds();
    expect(($this->price)())->toBe(120);

    $this->travel(31)->seconds();
    expect(($this->price)())->toBe(130);
});

it('uses the last copy while the host is down, and waits before asking again', function (int $ttl, int $retryAfter): void {
    ($this->inConsole)(true);
    config(['spectra.costs.catalog.ttl' => $ttl]);
    Http::fakeSequence('prices.test/*')->push(($this->catalog)(120))->push('Unavailable', 503)->push(($this->catalog)(130));
    Log::spy();

    ($this->price)();
    $this->travel(25)->hours();

    expect(($this->price)())->toBe(120)
        ->and(($this->price)())->toBe(120);
    Http::assertSentCount(2);
    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message) => Str::contains($message, 'the last copy'));

    $this->travel($retryAfter)->seconds();
    expect(($this->price)())->toBe(130);
})->with([
    'a copy kept for a day: an hour' => [86400, 3601],
    'no copy kept: a minute' => [0, 61],
]);

it('uses the bundled catalog when the first download fails', function (mixed $response): void {
    ($this->inConsole)(true);
    Http::fake(['prices.test/*' => $response]);
    Log::spy();

    expect(($this->price)())->toBe(100);
    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message) => Str::contains($message, 'the bundled catalog'));
})->with([
    'the host cannot be reached' => fn () => Http::failedConnection(),
    'an error page' => fn () => Http::response('<html>', 500),
    'not JSON' => fn () => Http::response('<html>'),
    'no models' => fn () => Http::response(['providers' => []]),
]);

it('uses the bundled catalog when the package has newer prices than the copy', function (): void {
    ($this->inConsole)(true);
    Http::fake(['prices.test/*' => Http::response(($this->catalog)(120, '2026-10-01T00:00:00+00:00'))]);

    expect(($this->price)())->toBe(100);
});

it('keeps the bundled prices of a provider the copy does not list', function (): void {
    ($this->inConsole)(true);
    Http::fake(['prices.test/*' => Http::response(($this->catalog)(120))]);

    expect(($this->price)('anthropic', 'claude-x'))->toBe(300)
        // The copy lists OpenAI without this model.
        ->and(($this->price)('openai', 'gpt-y'))->toBeNull();
});

it('keeps the bundled price of a model the copy lists in a way this version cannot read', function (): void {
    ($this->inConsole)(true);
    Http::fake(['prices.test/*' => Http::response([
        'generated_at' => '2026-12-01T00:00:00+00:00',
        'providers' => ['openai' => ['currency' => 'USD', 'models' => [
            // A tier a later version added: the whole entry can't be read.
            'gpt-x' => ['tiers' => [['tier' => 'standard', 'input_price' => 120, 'output_price' => 400], ['tier' => 'warp', 'input_price' => 500, 'output_price' => 900]]],
            'gpt-y' => ['tiers' => [['tier' => 'standard', 'input_price' => 45, 'output_price' => 120]]],
        ]]],
    ])]);

    expect(($this->price)())->toBe(100)
        ->and(($this->price)('openai', 'gpt-y'))->toBe(45);
});

it('puts your own pricing file on top of the latest prices', function (): void {
    ($this->inConsole)(true);
    $path = storage_path('framework/testing/pricing-'.uniqid().'.json');
    config(['spectra.costs.catalog.path' => $path]);
    (new PricingFile($path))->write(['providers' => ['openai' => ['models' => [
        'gpt-x' => ['tiers' => [['tier' => 'standard', 'input_price' => 90, 'output_price' => 360]]],
    ]]]]);
    Http::fake(['prices.test/*' => Http::response(($this->catalog)(120))]);

    expect(($this->price)())->toBe(90);

    File::delete($path);
});

it('downloads the catalog again when the cache lost the copy', function (): void {
    ($this->inConsole)(true);
    Http::fake(['prices.test/*' => Http::response(($this->catalog)(120), 200, ['ETag' => '"v1"'])]);
    ($this->price)();

    Cache::forget('spectra:pricing-remote:copy');
    PricingCatalog::flushCache();
    expect(($this->price)())->toBe(100);

    // Only one download a minute is started on its own.
    $this->travel(61)->seconds();
    expect(($this->price)())->toBe(120);
});

it('uses a copy another process stored after this one read its state', function (): void {
    Http::fakeSequence('prices.test/*')->push(($this->catalog)(120))->push(($this->catalog)(130));
    RemoteCatalog::fromConfig()->refresh();
    $reader = RemoteCatalog::fromConfig();

    RemoteCatalog::fromConfig()->refresh();

    expect((new PricingLookup(PricingCatalog::active($reader)))->get('openai', 'gpt-x')['input'])->toBe(130)
        ->and(RemoteCatalog::fromConfig()->version())->toBe($reader->version());
});

it('bills with the copy when the state of an older copy was written last', function (): void {
    ($this->inConsole)(true);
    Http::fakeSequence('prices.test/*')->push(($this->catalog)(120))->push(($this->catalog)(130));
    RemoteCatalog::fromConfig()->refresh();
    $olderState = Cache::get('spectra:pricing-remote');
    RemoteCatalog::fromConfig()->refresh();

    Cache::forever('spectra:pricing-remote', $olderState);

    expect(($this->price)())->toBe(130)
        ->and(($this->price)())->toBe(130);
    Http::assertSentCount(2);
});

it('does not use the copy of another url', function (): void {
    ($this->inConsole)(true);
    Http::fake(['prices.test/*' => Http::response(($this->catalog)(120)), 'mirror.test/*' => Http::failedConnection()]);
    ($this->price)();

    config(['spectra.costs.catalog.url' => 'https://mirror.test/catalog.json']);

    expect(($this->price)())->toBe(100);
});

it('never fetches with an empty url or in a test suite', function (string $url, string $environment): void {
    ($this->inConsole)(true);
    app()->detectEnvironment(fn (): string => $environment);
    config(['spectra.costs.catalog.url' => $url]);
    Http::fake();

    expect(($this->price)())->toBe(100);
    Http::assertNothingSent();
})->with([
    'empty url' => ['', 'production'],
    'test suite' => ['https://prices.test/catalog.json', 'testing'],
]);

it('prices requests from the bundled catalog, without a download per process, when the cache store is unusable', function (): void {
    ($this->inConsole)(true);
    config(['spectra.costs.catalog.store' => 'nope']);
    Http::fake();

    expect(($this->price)())->toBe(100)
        ->and(RemoteCatalog::fromConfig()->isDue())->toBeFalse();
    Http::assertNothingSent();
});

it('downloads nothing on its own when the cache store loses the copy after the request', function (string $driver): void {
    ($this->inConsole)(true);
    config(['cache.stores.short-lived' => ['driver' => $driver], 'cache.default' => 'short-lived']);
    Http::fake();

    expect(($this->price)())->toBe(100);
    Http::assertNothingSent();
})->with(['array', 'null']);

it('waits before asking again when the cache store cannot hold the copy', function (): void {
    ($this->inConsole)(true);
    $path = $this->cache;
    Cache::extend('full', fn () => Cache::repository(new class(resolve(Filesystem::class), $path) extends FileStore
    {
        public function forever($key, $value): bool
        {
            return $key !== 'spectra:pricing-remote:copy' && parent::forever($key, $value);
        }
    }));
    config(['cache.stores.full' => ['driver' => 'full'], 'cache.default' => 'full']);
    Http::fake(['prices.test/*' => Http::response(($this->catalog)(120))]);
    Log::spy();

    expect(($this->price)())->toBe(100)
        ->and(($this->price)())->toBe(100);
    Http::assertSentCount(1);
    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message) => Str::contains($message, "couldn't keep it"));
});

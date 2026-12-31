<?php

declare(strict_types=1);

use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Spectra\Pricing\ProviderPricing;
use Spectra\Support\Pricing\PricingCatalog;
use Spectra\Support\Pricing\PricingFile;
use Spectra\Support\Pricing\PricingLookup;
use Spectra\Tests\Fixtures\FakeCatalogs;

/**
 * With spectra.costs.catalog.index_cache on (the default), the pricing
 * lookup's index is kept in the cache store and rebuilt when a pricing file
 * changes, so the files are not parsed on every request. A cache that fails
 * never stops cost tracking.
 */
beforeEach(function (): void {
    config([
        'cache.default' => 'array',
        'spectra.costs.catalog.store' => null,
        'spectra.costs.catalog.index_cache' => true,
    ]);
    Cache::flush();

    $this->bundled = FakeCatalogs::useBundled();
    $this->path = storage_path('framework/testing/pricing-'.uniqid().'.json');
});

afterEach(function (): void {
    File::delete([$this->path, $this->bundled]);
});

it('keeps the index in the cache as plain arrays', function (): void {
    $lookup = PricingCatalog::lookup();

    expect(Cache::get('spectra:pricing')['index'])->toBe($lookup->index())
        ->and($lookup->get('openai', 'gpt-x')['input'])->toBe(100);
});

it('reuses the cached index in an app whose cache gives back no objects', function (): void {
    // What a new Laravel 13 app ships with, on a store that serializes as Redis and the database do.
    config(['cache.serializable_classes' => false, 'cache.stores.array.serialize' => true]);
    Cache::forgetDriver('array');
    Event::fake([KeyWritten::class]);

    PricingCatalog::lookup();
    $second = PricingCatalog::lookup();

    expect(Event::dispatched(KeyWritten::class, fn (KeyWritten $event): bool => $event->key === 'spectra:pricing'))->toHaveCount(1)
        ->and($second->get('openai', 'gpt-x')['input'])->toBe(100);
});

it('rebuilds the lookup when a pricing file changes', function (): void {
    config(['spectra.costs.catalog.path' => $this->path]);
    (new PricingFile($this->path))->write(['providers' => ['openai' => ['models' => [
        'gpt-x' => ['tiers' => [['tier' => 'standard', 'input_price' => 90, 'output_price' => 360]]],
    ]]]]);

    expect(PricingCatalog::lookup()->get('openai', 'gpt-x')['input'])->toBe(90);

    (new PricingFile($this->path))->write(['providers' => ['openai' => ['models' => [
        'gpt-x' => ['tiers' => [['tier' => 'standard', 'input_price' => 12345, 'output_price' => 360]]],
    ]]]]);

    expect(PricingCatalog::lookup()->get('openai', 'gpt-x')['input'])->toBe(12345);
});

it('uses a pricing file that was replaced while the index was built', function (): void {
    config(['spectra.costs.catalog.path' => $this->path]);
    $file = fn (int $input, array $providers = []) => (new PricingFile($this->path))->write(['providers' => [
        'openai' => ['models' => ['gpt-x' => ['tiers' => [['tier' => 'standard', 'input_price' => $input, 'output_price' => 360]]]]],
        ...$providers,
    ]]);
    // A provider without models is logged once the file has been read, so this replaces it in the middle of the build.
    $file(90, ['acme' => []]);
    Log::listen(fn () => $file(12345));

    expect(PricingCatalog::lookup()->get('openai', 'gpt-x')['input'])->toBe(90)
        ->and(PricingCatalog::lookup()->get('openai', 'gpt-x')['input'])->toBe(12345);
});

it('stores nothing while the cache is off', function (): void {
    config(['spectra.costs.catalog.index_cache' => false]);

    expect(PricingCatalog::lookup()->get('openai', 'gpt-x')['input'])->toBe(100)
        ->and(Cache::has('spectra:pricing'))->toBeFalse();
});

it('keeps the lookup until the prices change', function (): void {
    PricingCatalog::lookup();
    $this->travel(2)->days();

    expect(Cache::has('spectra:pricing'))->toBeTrue();
});

it('serializes to its index and back', function (): void {
    $lookup = new PricingLookup([
        FakeCatalogs::openai(),
        new ProviderPricing('acme', [
            'acme-video' => ['type' => 'video', 'pricing_unit' => 'second', 'variants' => ['720p' => ['audio' => 40, 'silent' => 20]], 'tiers' => [['tier' => 'standard', 'price_per_unit' => 40]]],
        ], 'EUR', toolCalls: ['web_search_call' => 1.5]),
    ]);

    $copy = unserialize(serialize($lookup));

    expect($copy)->toBeInstanceOf(PricingLookup::class)
        ->and($copy->get('openai', 'gpt-x-latest')['input'])->toBe(100)
        ->and($copy->get('openai', 'gpt-x', promptTokens: 300_000)['input'])->toBe(200)
        ->and($copy->getDisplayName('openai', 'image-x'))->toBe('Image X')
        ->and($copy->currency('acme'))->toBe('EUR')
        ->and($copy->getToolCallPricing('acme'))->toBe(['web_search_call' => 1.5])
        ->and($copy->toolCallCurrency('acme'))->toBe('EUR')
        ->and($copy->getVariants('acme', 'acme-video'))->toBe(['720p' => ['audio' => 40, 'silent' => 20]])
        ->and($copy->hasCatalog('ollama'))->toBeFalse();
});

it('builds the lookup from the files when the cache store is unusable, and warns once', function (): void {
    config(['spectra.costs.catalog.store' => 'nope']);
    Log::spy();

    expect(PricingCatalog::lookup()->get('openai', 'gpt-x')['input'])->toBe(100)
        ->and(PricingCatalog::lookup()->get('openai', 'gpt-y')['input'])->toBe(30);

    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message) => Str::contains($message, 'pricing cache'));
});

it('is used by the lookup the container resolves', function (): void {
    $lookup = resolve(PricingLookup::class);

    expect(Cache::get('spectra:pricing')['index'])->toBe($lookup->index());
});

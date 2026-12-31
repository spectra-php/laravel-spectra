<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Spectra\Enums\PricingUnit;
use Spectra\Pricing\ProviderPricing;
use Spectra\Support\Pricing\PricingLookup;
use Workbench\App\Console\Commands\PricingDriftCommand;
use Workbench\App\Pricing\DriftFinding;
use Workbench\App\Pricing\ModelsDevDrift;

/**
 * spectra:pricing-drift (workbench, maintainers only) compares the catalog
 * with models.dev and reports what differs, minus what the baseline accepts.
 */
beforeEach(function (): void {
    $this->app->instance(PricingLookup::class, new PricingLookup([new ProviderPricing('openai', [
        'gpt-x' => ['capabilities' => ['text'], 'tiers' => [
            ['tier' => 'standard', 'input_price' => 100, 'output_price' => 400, 'cached_input_price' => 10],
            ['tier' => 'standard', 'input_price' => 200, 'output_price' => 600, 'above_input_tokens' => 200_000],
        ]],
        'gpt-x-image' => ['capabilities' => ['images'], 'tiers' => [['tier' => 'standard', 'input_price' => 50, 'output_price' => 300, 'image_output_price' => 3000]]],
        'gpt-x-tts' => ['pricing_unit' => PricingUnit::Characters->value, 'tiers' => [['tier' => 'standard', 'price_per_unit' => 1500]]],
    ])]));

    $this->catalog = [
        'openai' => ['models' => [
            'gpt-x' => ['cost' => [
                'input' => 1, 'output' => 4.5, 'cache_read' => 0.1, 'cache_write' => 0,
                'tiers' => [['input' => 3, 'output' => 6, 'cache_read' => 0.3, 'tier' => ['type' => 'context', 'size' => 200_000]]],
            ]],
            'gpt-x-2026-01-01' => ['cost' => ['input' => 1, 'output' => 4]],
            'gpt-x-image' => ['cost' => ['input' => 0.5, 'output' => 30]],
            'gpt-x-tts' => ['cost' => ['input' => 99, 'output' => 0]],
            'gpt-new' => ['cost' => ['input' => 2, 'output' => 8]],
            'gpt-old' => ['status' => 'deprecated', 'cost' => ['input' => 2, 'output' => 8]],
            'gpt-unpriced' => ['cost' => ['input' => 0, 'output' => 0]],
            'gpt-no-cost' => [],
        ]],
        // OpenRouter reports its own costs and has no catalog to compare.
        'openrouter' => ['models' => [
            'vendor/not-compared' => ['cost' => ['input' => 1, 'output' => 1]],
        ]],
    ];

    $this->source = tempnam(sys_get_temp_dir(), 'models-dev');
    $this->baseline = tempnam(sys_get_temp_dir(), 'drift-baseline');
    File::delete($this->baseline);
    File::put($this->source, json_encode($this->catalog, JSON_THROW_ON_ERROR));

    $this->app->make(Kernel::class)->registerCommand($this->app->make(PricingDriftCommand::class));
});

afterEach(function (): void {
    File::delete($this->source);
    File::delete($this->baseline);
});

it('reports differing prices and missing models, as Spectra bills them', function (): void {
    $findings = Arr::map(resolve(ModelsDevDrift::class)->compare($this->catalog),
        fn (DriftFinding $f): array => [$f->kind, $f->model, $f->field, $f->spectra, $f->modelsDev]);

    expect($findings)->toBe([
        ['price', 'gpt-x', 'output', 400.0, 450.0],
        ['price', 'gpt-x', 'input above 200000', 200.0, 300.0],
        // The long-context row has no cached price, so Spectra bills its input price.
        ['price', 'gpt-x', 'cached_input above 200000', 200.0, 30.0],
        ['missing', 'gpt-new', 'model', null, 200.0],
    ]);
});

it('fails with new findings and passes once they are in the baseline', function (): void {
    $options = ['--source' => $this->source, '--baseline' => $this->baseline];

    $this->artisan('spectra:pricing-drift', $options)
        ->expectsOutputToContain('4 new findings (3 differing prices, 1 missing models), 0 already in the baseline.')
        ->assertFailed();

    $this->artisan('spectra:pricing-drift', [...$options, '--update-baseline' => true])->assertSuccessful();

    expect(json_decode(File::get($this->baseline), associative: true, depth: 512, flags: JSON_THROW_ON_ERROR))->toBe([
        'openai|gpt-new|model' => null,
        'openai|gpt-x|cached_input above 200000' => 30.0,
        'openai|gpt-x|input above 200000' => 300.0,
        'openai|gpt-x|output' => 450.0,
    ]);

    $this->artisan('spectra:pricing-drift', $options)
        ->expectsOutputToContain('0 new findings (0 differing prices, 0 missing models), 4 already in the baseline.')
        ->assertSuccessful();
});

it('reports a baselined price again when models.dev changes it', function (): void {
    File::put($this->baseline, json_encode(['openai|gpt-x|output' => 450.0, 'openai|gone|model' => null], JSON_THROW_ON_ERROR));
    $this->catalog['openai']['models']['gpt-x']['cost']['output'] = 5;
    File::put($this->source, json_encode($this->catalog, JSON_THROW_ON_ERROR));

    $this->artisan('spectra:pricing-drift', ['--source' => $this->source, '--baseline' => $this->baseline])
        ->expectsOutputToContain('4 new findings')
        ->expectsOutputToContain('1 baseline entries no longer apply.')
        ->assertFailed();
});

it('writes the findings to a markdown report', function (): void {
    $markdown = tempnam(sys_get_temp_dir(), 'drift-report');

    $this->artisan('spectra:pricing-drift', ['--source' => $this->source, '--baseline' => $this->baseline, '--markdown' => $markdown])->assertFailed();

    expect(File::get($markdown))
        ->toContain('| openai | `gpt-x` | output | 400 | 450 |')
        ->toContain('| openai | `gpt-new` | 200 | 800 |');

    File::delete($markdown);
});

it('downloads models.dev when no source is given', function (): void {
    Http::fake([PricingDriftCommand::SOURCE => Http::response($this->catalog)]);

    $this->artisan('spectra:pricing-drift', ['--baseline' => $this->baseline])
        ->expectsOutputToContain('4 new findings (3 differing prices, 1 missing models), 0 already in the baseline.')
        ->assertFailed();
});

it('fails when models.dev cannot be loaded', function (): void {
    Http::fake([PricingDriftCommand::SOURCE => Http::response('', 503)]);

    $this->artisan('spectra:pricing-drift', ['--baseline' => $this->baseline])
        ->expectsOutputToContain('Could not load models.dev')
        ->assertFailed();
});

<?php

declare(strict_types=1);

use Illuminate\Support\Arr;
use Spectra\Enums\PricingTier;
use Spectra\Enums\PricingUnit;
use Spectra\Support\Pricing\ModelDefinition;
use Spectra\Support\Pricing\PricingCatalog;

/**
 * Guardrails over the bundled pricing catalog. These prevent the class of
 * bug where a model silently bills $0: one the parser leaves out because of
 * its unit or tiers, one whose standard tier states no price, or fal.ai
 * video prices that drift from their variants. Every bundled provider/model
 * is checked.
 */

/** @return array<int, array{0: string, 1: string, 2: array<string, mixed>, 3: array<int, array<string, mixed>>}> */
function spectraCatalogRows(): array
{
    $rows = [];

    foreach (PricingCatalog::bundled() as $provider => $pricing) {
        foreach ($pricing->models() as $definition) {
            $rows[] = [
                $provider,
                $definition->getInternalName(),
                $definition->toModelArray(),
                $definition->toTiersArray(),
            ];
        }
    }

    return $rows;
}

it('bundles a catalog for every built-in provider it prices itself', function (): void {
    expect(array_keys(PricingCatalog::bundled()))->toBe([
        'anthropic', 'cerebras', 'cohere', 'deepinfra', 'elevenlabs', 'falai', 'fireworks', 'google', 'groq', 'mistral', 'openai', 'replicate', 'scaleway', 'together', 'xai',
    ]);
});

it('lists a pricing page for every provider, to check its prices on', function (): void {
    foreach (PricingCatalog::bundled() as $provider => $pricing) {
        expect($pricing->sources())->not->toBeEmpty("{$provider} lists no pricing page to check its prices on");
    }
});

it('prices the separately billed tool calls of OpenAI, Anthropic and xAI', function (): void {
    $bundled = PricingCatalog::bundled();

    expect($bundled['openai']->toolCallPricing())->toHaveKeys(['web_search_call', 'file_search_call', 'code_interpreter_call'])
        ->and($bundled['anthropic']->toolCallPricing())->toHaveKey('web_search_requests')
        ->and($bundled['xai']->toolCallPricing())->toHaveKey('x_search_post');
});

it('parses every model in the bundled file', function (): void {
    $bundled = PricingCatalog::bundled();

    // A model with an unknown unit or tier, or without a standard tier, is left out with only a warning.
    foreach (PricingCatalog::bundledFile()->read()['providers'] as $provider => $section) {
        $ids = Arr::map(array_keys($section['models']), fn (int|string $id): string => (string) $id);

        expect($ids)->not->toBeEmpty("{$provider} has no models")
            ->and(Arr::map($bundled[$provider]->models(), fn (ModelDefinition $model): string => $model->getInternalName()))->toBe($ids, "{$provider} has a model that doesn't parse");
    }
});

it('gives per-unit models a billable price on the standard tier', function (): void {
    foreach (spectraCatalogRows() as [$provider, $name, $model, $tiers]) {
        if ($model['pricing_unit'] === PricingUnit::Tokens->value) {
            continue;
        }

        $standard = collect($tiers)->firstWhere('tier', PricingTier::Standard->value);

        expect($standard['price_per_unit'] ?? 0)->toBeGreaterThan(0, "{$provider}/{$name} is priced per {$model['pricing_unit']} but its standard tier has no price_per_unit (would always bill 0)");
    }
});

it('states an input and an output price for every token model', function (): void {
    // Read from the file: parsing turns a missing price into 0.
    foreach (PricingCatalog::bundledFile()->read()['providers'] as $provider => $section) {
        foreach ($section['models'] as $id => $model) {
            if (($model['pricing_unit'] ?? PricingUnit::Tokens->value) !== PricingUnit::Tokens->value) {
                continue;
            }

            $standard = collect($model['tiers'])->first(fn (array $tier): bool => ($tier['tier'] ?? PricingTier::Standard->value) === PricingTier::Standard->value);

            expect($standard)->toHaveKeys(['input_price', 'output_price'], "{$provider}/{$id}");
        }
    }
});

it('uses only catalog types the model type resolution knows', function (): void {
    $valid = ['text', 'embedding', 'image', 'audio', 'video'];

    foreach (spectraCatalogRows() as [$provider, $name, $model, $tiers]) {
        expect($model['type'])->toBeIn($valid, "{$provider}/{$name} uses unknown type '{$model['type']}'");
    }
});

it('never lists the same model id or alias twice within a provider', function (): void {
    $seen = [];

    foreach (spectraCatalogRows() as [$provider, $name, $model, $tiers]) {
        foreach ([$name, ...$model['aliases']] as $id) {
            expect($seen)->not->toHaveKey("{$provider}|{$id}", message: "{$provider}/{$id} is listed by both {$name} and ".($seen["{$provider}|{$id}"] ?? ''));

            $seen["{$provider}|{$id}"] = $name;
        }
    }
});

it('prices every fal.ai video model with variants at its first resolution with audio', function (): void {
    $checked = 0;

    foreach (PricingCatalog::bundled()['falai']->models() as $definition) {
        $variants = $definition->getVariants();

        if ($variants === []) {
            continue;
        }

        $model = $definition->getInternalName();
        $standard = collect($definition->toTiersArray())->firstWhere('tier', PricingTier::Standard->value);

        expect($definition->toModelArray()['pricing_unit'])->toBe(PricingUnit::Second->value, $model)
            ->and($standard['price_per_unit'])->toEqual(Arr::first($variants)['audio'], $model);

        foreach ($variants as $resolution => $prices) {
            expect($prices['audio'])->toBeGreaterThan(0, "{$model} {$resolution} with audio")
                ->and($prices['silent'])->toBeGreaterThan(0, "{$model} {$resolution} without audio");
        }

        $checked++;
    }

    expect($checked)->toBeGreaterThan(0);
});

it('lists variants for every per-second fal.ai video model', function (): void {
    foreach (PricingCatalog::bundled()['falai']->models() as $definition) {
        $model = $definition->toModelArray();

        if ($model['type'] !== 'video' || $model['pricing_unit'] !== PricingUnit::Second->value) {
            continue;
        }

        expect($definition->getVariants())->not->toBeEmpty("{$definition->getInternalName()} has no resolution / audio prices");
    }
});

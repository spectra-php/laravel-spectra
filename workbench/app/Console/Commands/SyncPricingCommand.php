<?php

declare(strict_types=1);

namespace Workbench\App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use RuntimeException;
use Spectra\Enums\PricingUnit;
use Spectra\Pricing\ProviderPricing;
use Spectra\Support\Pricing\PricingCatalog;
use Workbench\App\Pricing\Feeds\FeedPriceMapper;
use Workbench\App\Pricing\Feeds\LiteLlmFeed;
use Workbench\App\Pricing\Feeds\PriceChange;
use Workbench\App\Pricing\Feeds\ProviderSync;
use Workbench\App\Pricing\SyncPricingFile;

/**
 * Maintainer tool: reads LiteLLM's cost map, a public price feed, and writes
 * the prices that differ to the pricing catalog
 * (resources/pricing/catalog.json), changing its models in place. No key.
 *
 * Run with `composer pricing-sync`. The daily pricing-sync workflow runs it
 * and opens a pull request with the result; apps read the catalog from the
 * main branch, so merging that pull request publishes the prices.
 *
 * The feed covers every provider in the catalog except Scaleway, whose
 * prices are kept by hand. OpenRouter is not in the catalog at all: it
 * reports each request's cost in the response, and Spectra records that.
 */
#[Description(description: "Write the prices that differ from LiteLLM's cost map to the pricing catalog")]
#[Signature(signature: 'spectra:pricing-sync
                            {provider?* : Providers to sync (default: every provider the feed covers)}
                            {--dry-run : Show the changes without writing the file}
                            {--declined= : The file of declined feed changes (default: resources/pricing/declined.json)}
                            {--decline : Record every change the feed would make to the catalog now as declined, and write no prices}')]
class SyncPricingCommand extends Command
{
    /**
     * Compare each provider's feed with the catalog and write the prices that differ.
     */
    public function handle(SyncPricingFile $syncPricingFile, FeedPriceMapper $mapper): int
    {
        $file = PricingCatalog::bundledFile();

        try {
            $file->read();
        } catch (RuntimeException $runtimeException) {
            $this->components->error("{$runtimeException->getMessage()} Fix or delete it, then run the command again.");

            return self::FAILURE;
        }

        $providers = $this->providersToSync();

        if ($providers === null) {
            return self::FAILURE;
        }

        $declinedPath = $this->declinedPath();

        try {
            $result = $syncPricingFile($providers, dryRun: $this->option('dry-run') === true, decline: $this->option('decline') === true, declinedPath: $declinedPath);
        } catch (RuntimeException $runtimeException) {
            $this->components->error($runtimeException->getMessage());
            $this->components->error('Nothing was written.');

            return self::FAILURE;
        }

        foreach ($result->notices as $notice) {
            $this->components->error($notice);
        }

        foreach ($result->providers as $provider => $providerSync) {
            $this->newLine();
            $this->components->twoColumnDetail("<fg=cyan;options=bold>{$provider}</>", 'LiteLLM');
            $this->report($mapper, $providerSync);
        }

        $this->newLine();

        if ($result->declined !== null && $this->option('dry-run') === true) {
            $this->components->info("Dry run: {$result->declined} changes would be declined. Nothing was written.");

            return self::SUCCESS;
        }

        if ($result->declined !== null) {
            $this->components->info("Declined {$result->declined} changes in {$this->displayPath($declinedPath)}. No price was written.");

            return self::SUCCESS;
        }

        if ($result->staleDeclines > 0 && $providers === []) {
            $this->components->warn("{$result->staleDeclines} declined changes no longer apply. Run with --decline to drop them.");
        }

        if (! $result->changed) {
            $this->components->info('The catalog already has every price the feed has. Nothing was written.');

            return self::SUCCESS;
        }

        if (! $result->written) {
            $this->components->info('Dry run: nothing was written.');

            return self::SUCCESS;
        }

        $this->components->info("Saved to {$this->displayPath($file->path())}. Check each change against the provider's pricing page before you merge it.");

        return self::SUCCESS;
    }

    /**
     * Get the providers to sync: the named ones, or none for every provider
     * the feed covers. Null after reporting one it doesn't cover.
     *
     * @return list<string>|null
     */
    protected function providersToSync(): ?array
    {
        $covered = array_keys(Arr::where(PricingCatalog::bundled(), fn (ProviderPricing $pricing, string $provider): bool => LiteLlmFeed::covers($provider)));
        $requested = array_values(collect($this->argument('provider'))->filter()->all());

        foreach ($requested as $provider) {
            if (! in_array($provider, $covered, strict: true)) {
                $this->components->error("The price feed doesn't cover '{$provider}'. It covers: ".implode(', ', $covered).'.');

                return null;
            }
        }

        return $requested;
    }

    /**
     * Get the path of the declined changes file: --declined, else the one
     * kept next to the catalog.
     */
    protected function declinedPath(): string
    {
        $path = $this->option('declined');

        return is_string($path) && filled($path) ? $path : SyncPricingFile::declinedPath();
    }

    /**
     * Print the rows found, the price changes and the skipped rows for one provider.
     */
    protected function report(FeedPriceMapper $mapper, ProviderSync $sync): void
    {
        $result = $sync->result;

        $this->components->twoColumnDetail(
            "{$sync->rows} rows, {$result->matchedModels} catalog models found",
            count($result->changes).' price changes, '.count($result->newModels)." new models, {$sync->declined} declined",
        );

        if ($result->changes !== []) {
            $this->table(
                ['Model', 'Tier', 'Price', 'Ours', 'Feed'],
                collect($result->changes)->map(fn (PriceChange $change): array => [
                    $change->model.(in_array($change->model, $result->newModels, strict: true) ? ' <fg=green>(new)</>' : ''),
                    $change->tier.($change->aboveInputTokens !== null ? ' > '.number_format($change->aboveInputTokens) : ''),
                    $mapper->label($change->field),
                    $this->money($change->old, $change),
                    $this->money($change->new, $change),
                ])->all(),
            );
        }

        foreach ($result->skipped as $reason) {
            $this->components->warn($reason);
        }
    }

    /**
     * Format a price in cents as a currency amount per 1M tokens, per 1M characters or per unit.
     */
    protected function money(?float $cents, PriceChange $change): string
    {
        if ($cents === null) {
            return '—';
        }

        $amount = rtrim(rtrim(number_format($cents / 100, 6, '.', ''), '0'), '.');

        return match (true) {
            $change->field !== 'price_per_unit' => "{$amount} /1M",
            $change->unit === PricingUnit::Characters->value => "{$amount} /1M chars",
            default => "{$amount} /{$change->unit}",
        };
    }

    /**
     * Show a path inside the app relative to its root.
     */
    protected function displayPath(string $path): string
    {
        $root = base_path(DIRECTORY_SEPARATOR);

        return Str::startsWith($path, $root) ? Str::after($path, $root) : $path;
    }
}

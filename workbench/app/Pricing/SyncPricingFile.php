<?php

declare(strict_types=1);

namespace Workbench\App\Pricing;

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;
use Spectra\Pricing\ProviderPricing;
use Spectra\Support\Pricing\PricingCatalog;
use Workbench\App\Pricing\Feeds\LiteLlmFeed;
use Workbench\App\Pricing\Feeds\ModelsDevPrices;
use Workbench\App\Pricing\Feeds\PricingFileSync;
use Workbench\App\Pricing\Feeds\PricingSync;

/**
 * Reads LiteLLM's cost map and writes the prices that differ to the pricing
 * catalog (resources/pricing/catalog.json), changing its models in place.
 * Used by spectra:pricing-sync, which only maintainers and CI run: apps read
 * the catalog from the repository's main branch.
 */
class SyncPricingFile
{
    /**
     * Create a new sync pricing file action instance.
     */
    public function __construct(
        private readonly PricingSync $sync,
    ) {}

    /**
     * Sync the catalog with the feed.
     *
     * @param  list<string>  $providers  The providers to sync; empty for every provider the feed covers.
     * @param  bool  $decline  Record every change the feed would make as declined, and write no prices.
     * @param  string|null  $declinedPath  The declined changes file; null for the one next to the catalog.
     *
     * @throws RuntimeException When a file can't be read or the feed can't be loaded.
     */
    public function __invoke(array $providers = [], bool $dryRun = false, bool $decline = false, ?string $declinedPath = null): PricingFileSync
    {
        $file = PricingCatalog::bundledFile();
        $fileContents = $file->read();

        $catalogs = Arr::where(PricingCatalog::bundled(), fn (ProviderPricing $pricing, string $provider): bool => LiteLlmFeed::covers($provider)
            && ($providers === [] || in_array($provider, $providers, strict: true)));

        $declinedPath ??= self::declinedPath();
        $previouslyDeclined = $this->readDeclined($declinedPath);
        $declined = $decline ? [] : $previouslyDeclined;

        $feed = LiteLlmFeed::fetch();
        $notices = [];

        try {
            $modelsDev = ModelsDevPrices::fetch();
        } catch (RuntimeException $runtimeException) {
            $modelsDev = null;
            $notices[] = $runtimeException->getMessage();
        }

        $before = $fileContents['providers'];
        $results = [];
        $nowDeclined = [];
        $usedDeclines = [];

        foreach ($catalogs as $provider => $pricing) {
            $providerSync = $this->sync->sync($pricing, $feed->rows($pricing), $declined, $modelsDev);
            $results[$provider] = $providerSync;
            $usedDeclines = [...$usedDeclines, ...$providerSync->usedDeclines];
            $nowDeclined = [...$nowDeclined, ...$this->sync->declineAll($provider, $providerSync->result)];

            foreach ($providerSync->result->models as $id => $entry) {
                $fileContents['providers'][$provider]['models'][$id] = $entry;
            }
        }

        // Loose on purpose: a price read from the file as 90 is the same price as a synced 90.0.
        $changed = $fileContents['providers'] != $before;
        $written = false;
        $declinedCount = null;

        if ($decline) {
            // Providers that were not synced keep what they had declined.
            $nowDeclined += Arr::where($previouslyDeclined, fn (mixed $value, string $key): bool => ! isset($catalogs[Str::before($key, '|')]));
            ksort($nowDeclined);
            $declinedCount = count($nowDeclined);

            if (! $dryRun) {
                File::put($declinedPath, json_encode($nowDeclined, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR)."\n");
            }
        } elseif ($changed && ! $dryRun) {
            ksort($fileContents['providers']);
            $file->write(['generated_at' => now()->toIso8601String(), 'providers' => $fileContents['providers']]);
            PricingCatalog::flushCache();
            $written = true;
        }

        return new PricingFileSync(
            path: $file->path(),
            providers: $results,
            notices: $notices,
            changed: $changed,
            written: $written,
            declined: $declinedCount,
            staleDeclines: count(array_diff_key($previouslyDeclined, array_flip($usedDeclines))),
            models: $this->countModels($fileContents['providers']),
        );
    }

    /**
     * Get the path of the declined changes file kept next to the catalog.
     */
    public static function declinedPath(): string
    {
        return dirname(__DIR__, 3).'/resources/pricing/declined.json';
    }

    /**
     * Count the models a file's provider sections hold.
     *
     * @param  array<array-key, mixed>  $providers
     */
    protected function countModels(array $providers): int
    {
        $count = 0;

        foreach ($providers as $section) {
            if (is_array($section) && is_array($section['models'] ?? null)) {
                $count += count($section['models']);
            }
        }

        return $count;
    }

    /**
     * Read the declined changes: key => the feed price that was declined, in
     * cents (null for a whole model). Empty when the file isn't there.
     *
     * @return array<string, float|null>
     *
     * @throws RuntimeException When the file isn't a JSON object: read as empty,
     *                          every declined price would be written.
     */
    protected function readDeclined(string $path): array
    {
        if (! File::exists($path)) {
            return [];
        }

        $declined = json_decode(File::get($path), associative: true);

        throw_unless(is_array($declined), RuntimeException::class, "The declined changes file at {$path} is not valid JSON.");

        return collect($declined)
            ->mapWithKeys(fn (mixed $value, int|string $key): array => [(string) $key => is_numeric($value) ? (float) $value : null])
            ->all();
    }
}

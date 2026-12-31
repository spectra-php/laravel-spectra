<?php

declare(strict_types=1);

namespace Spectra\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use RuntimeException;
use Spectra\Support\Pricing\PricingCatalog;
use Spectra\Support\Pricing\RemoteCatalog;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Downloads the latest pricing catalog now, instead of when the copy in the
 * cache is a day old: after a deploy that cleared the cache, or for a price
 * change that was just published.
 */
#[AsCommand(name: 'spectra:pricing-fetch')]
#[Description(description: 'Download the latest pricing catalog now')]
#[Signature(signature: 'spectra:pricing-fetch')]
class FetchPricingCommand extends Command
{
    /**
     * Download the catalog and say what Spectra bills with.
     */
    public function handle(): int
    {
        $remote = RemoteCatalog::fromConfig();

        if (! $remote instanceof RemoteCatalog) {
            $this->components->error('SPECTRA_PRICING_URL is empty, so Spectra bills with the catalog bundled with the package.');

            return self::FAILURE;
        }

        if (! $remote->canKeepCopy()) {
            $this->components->error('Spectra keeps the downloaded prices in its cache store, and this one (array, null or unreachable) loses them when the command ends. Set SPECTRA_PRICING_CACHE_STORE to a store that keeps them.');

            return self::FAILURE;
        }

        try {
            $changed = $remote->refresh();
        } catch (RuntimeException $runtimeException) {
            $this->components->error("Spectra {$runtimeException->getMessage()}");

            return self::FAILURE;
        }

        $generatedAt = $remote->generatedAt() ?? 'an unknown date';
        $this->components->info($changed
            ? "Fetched {$remote->models()} models, prices of {$generatedAt}."
            : "Already up to date: {$remote->models()} models, prices of {$generatedAt}.");

        if (! PricingCatalog::billsWithRemote($remote)) {
            $this->components->warn('The catalog bundled with the package is newer, so Spectra bills with that one.');
        }

        return self::SUCCESS;
    }
}

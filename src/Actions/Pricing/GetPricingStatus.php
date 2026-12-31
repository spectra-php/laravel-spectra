<?php

declare(strict_types=1);

namespace Spectra\Actions\Pricing;

use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use RuntimeException;
use Spectra\Data\Responses\PricingStatusResponse;
use Spectra\Support\Maintenance\MaintenanceAccess;
use Spectra\Support\Maintenance\MaintenanceHistory;
use Spectra\Support\Pricing\PricingCatalog;
use Spectra\Support\Pricing\PricingFile;
use Spectra\Support\Pricing\RemoteCatalog;
use Spectra\Support\Value;

/**
 * What the dashboard's prices card shows: the catalog bundled with Spectra,
 * the latest prices from the configured URL, the app's own pricing file (whether it exists and what it holds) and the
 * cache, plus whether the current user may recalculate the stored requests'
 * costs from the card and what the last recalculation did.
 */
class GetPricingStatus
{
    /**
     * Get the pricing status.
     */
    public function __invoke(): PricingStatusResponse
    {
        $file = PricingCatalog::userFile();

        return new PricingStatusResponse(
            bundled: $this->summarise(PricingCatalog::bundledFile()),
            remote: $this->remoteStatus(),
            file: $file instanceof PricingFile ? $this->summarise($file) : null,
            cache: ['enabled' => PricingCatalog::cacheEnabled(), 'store' => PricingCatalog::cacheStoreName()],
            can_manage: MaintenanceAccess::allowed(),
            runs_on_queue: (bool) config('spectra.queue.enabled'),
            queue_name: is_string($queue = config('spectra.queue.queue')) && $queue !== '' ? $queue : null,
            pending: MaintenanceHistory::isPending(MaintenanceHistory::RECALCULATE_COSTS),
            last_recalculation: MaintenanceHistory::last(MaintenanceHistory::RECALCULATE_COSTS),
        );
    }

    /**
     * Get what is known about the remote catalog, without asking for it.
     *
     * @return array{url: string, cached: bool, used: bool, generated_at: ?string, fetched_at: ?string, models: int, error: ?string}|null
     */
    protected function remoteStatus(): ?array
    {
        $remote = RemoteCatalog::fromConfig();

        if (! $remote instanceof RemoteCatalog) {
            return null;
        }

        $fetchedAt = $remote->fetchedAt();

        return [
            'url' => $remote->url(),
            'cached' => $remote->isCached(),
            'used' => PricingCatalog::billsWithRemote($remote),
            'generated_at' => $remote->generatedAt(),
            'fetched_at' => $fetchedAt !== null ? Date::createFromTimestamp($fetchedAt)->toIso8601String() : null,
            'models' => $remote->models(),
            'error' => $remote->error(),
        ];
    }

    /**
     * Summarise a pricing file: its path, when it was generated, and the models per provider.
     *
     * @return array<string, mixed>
     */
    protected function summarise(PricingFile $file): array
    {
        $path = $file->path();
        $projectRoot = base_path(DIRECTORY_SEPARATOR);
        $summary = [
            'path' => Str::startsWith($path, $projectRoot) ? Str::after($path, $projectRoot) : $path,
            'exists' => $file->exists(),
            'generated_at' => null,
            'error' => null,
            'models' => 0,
            'providers' => [],
        ];

        try {
            $prices = $file->read();
        } catch (RuntimeException $runtimeException) {
            return [...$summary, 'error' => $runtimeException->getMessage()];
        }

        $summary['generated_at'] = is_string($prices['generated_at'] ?? null) ? $prices['generated_at'] : null;
        $summary['providers'] = collect((array) $prices['providers'])->map(fn (mixed $section): array => [
            'scraped_at' => is_array($section) && is_string($section['scraped_at'] ?? null) ? $section['scraped_at'] : null,
            'models' => is_array($section) && is_array($section['models'] ?? null) ? count($section['models']) : 0,
        ])->all();
        $summary['models'] = Value::int(collect($summary['providers'])->sum('models'));

        return $summary;
    }
}

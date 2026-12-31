<?php

declare(strict_types=1);

namespace Spectra\Support\Pricing;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\NullStore;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Spectra\Support\Value;
use Throwable;

/**
 * The pricing catalog at `spectra.costs.catalog.url`: by default the one on
 * the main branch of Spectra's repository, so an app bills with a reviewed
 * price change without updating the package.
 *
 * The last good copy is kept in the cache without an expiry. It is what
 * Spectra bills with while the host is down, so it must outlive the time
 * after which a newer one is asked for (`ttl`). What is known about the copy
 * (`state`) is a small entry of its own, because every process reads it and
 * only a rebuild of the pricing index needs the catalog itself.
 */
class RemoteCatalog
{
    protected const STATE_KEY = 'spectra:pricing-remote';

    protected const COPY_KEY = 'spectra:pricing-remote:copy';

    protected const LOCK_KEY = 'spectra:pricing-remote:lock';

    /** Seconds to wait after a failed download, so an outage doesn't cost every process the timeout. */
    protected const RETRY_CACHED = 3600;

    protected const RETRY_LIVE = 60;

    /**
     * A URL with its user name, password, query string and fragment apart. An
     * HTTP error names the URL in the client's own spelling (a hidden
     * password, a lower-case host), so it can't be found as it is configured.
     * The password ends at the last `@` before the path: it may hold one itself.
     */
    protected const URL_WITH_SECRETS = '~(\w+://)(?:[^/\s]*@)?([^\s?#]*)(?:[?#]\S*)?~';

    /** @var array<string, mixed>|null What is known about the stored copy. */
    protected ?array $state = null;

    /** @var array<string, mixed>|null The decoded copy, once it was read or downloaded. */
    protected ?array $prices = null;

    /** Whether the cache can be read. Without it a cached catalog would be downloaded by every process. */
    protected bool $isCacheReadable = true;

    /**
     * Create a new remote catalog instance.
     *
     * @param  int  $ttl  Seconds before a newer copy is asked for. With 0 the URL is asked each time the prices are loaded.
     * @param  int  $timeout  Seconds to wait for the host.
     */
    public function __construct(
        protected string $url,
        protected int $ttl = 86400,
        protected int $timeout = 5,
        protected ?string $store = null,
    ) {
        $this->loadState();
    }

    /**
     * Get the configured remote catalog, or null when `spectra.costs.catalog.url` is empty.
     */
    public static function fromConfig(): ?self
    {
        $url = config('spectra.costs.catalog.url');

        if (! is_string($url) || blank($url)) {
            return null;
        }

        $ttl = Value::int(config('spectra.costs.catalog.ttl', 86400));

        return new self(
            $url,
            // Under a minute would ask the host about as often as not keeping a copy, without saying so.
            $ttl > 0 ? max(60, $ttl) : 0,
            max(1, Value::int(config('spectra.costs.catalog.timeout', 5))),
            PricingCatalog::cacheStoreName(),
        );
    }

    /**
     * Get the URL to show and log: without a password or query string, which
     * can hold the token of a private copy.
     */
    public function url(): string
    {
        return Str::before((string) preg_replace('~^(\w+://)[^/]*@~', '$1', $this->url), '?');
    }

    /**
     * Determine if a copy is used until it is `ttl` seconds old, rather than
     * the URL being asked each time the prices are loaded.
     */
    public function isCached(): bool
    {
        return $this->ttl > 0;
    }

    /**
     * Get what identifies the copy's contents, or null when there is no copy.
     */
    public function version(): ?string
    {
        return Value::stringOrNull($this->state['version'] ?? null);
    }

    /**
     * Get when the copy's prices were generated, as the catalog says it.
     */
    public function generatedAt(): ?string
    {
        return Value::stringOrNull($this->state['generated_at'] ?? null);
    }

    /**
     * Get how many models the copy holds.
     */
    public function models(): int
    {
        return Value::int($this->state['models'] ?? 0);
    }

    /**
     * Get when the host last confirmed the copy, as a Unix timestamp.
     */
    public function fetchedAt(): ?int
    {
        return Value::intOrNull($this->state['fetched_at'] ?? null);
    }

    /**
     * Get why the last download failed, or null when it didn't.
     */
    public function error(): ?string
    {
        return Value::stringOrNull($this->state['error'] ?? null);
    }

    /**
     * Get the copy's contents, or null when there is none.
     *
     * The copy and its state are two cache entries, so one can be newer than
     * the other while another process refreshes, or after two refreshed at
     * once. The copy is what there is to bill with: the state follows it.
     *
     * @return array<string, mixed>|null
     */
    public function prices(): ?array
    {
        if ($this->prices !== null || $this->version() === null) {
            return $this->prices;
        }

        $copy = $this->storedCopy();

        if ($copy === null) {
            // The store evicted the copy but kept its state: start over, so it is downloaded again.
            $this->state = null;
            rescue(fn () => $this->cache()->forget(self::STATE_KEY), report: false);

            return null;
        }

        if ($copy['version'] !== $this->version()) {
            // Another process stored this copy after the state was read here.
            $this->loadState();
        }

        if ($copy['version'] !== $this->version()) {
            // The state of an older copy was written last, so it is written again for this one.
            $this->saveState([...(array) $this->state, ...$this->describe($copy['version'], $copy['prices']), 'etag' => null]);
        }

        return $this->prices = $copy['prices'];
    }

    /**
     * Determine if the cache store keeps the copy for the next process. The
     * array and null stores don't, so every request would download it again.
     */
    public function canKeepCopy(): bool
    {
        if (! $this->isCacheReadable) {
            return false;
        }

        $store = rescue(fn () => $this->cache()->getStore(), report: false);

        return $store !== null && ! $store instanceof ArrayStore && ! $store instanceof NullStore;
    }

    /**
     * Determine if a newer copy should be asked for now.
     *
     * Never in an app's test suite: its tests would call the network, or
     * count a request they didn't make.
     */
    public function isDue(): bool
    {
        if (app()->runningUnitTests()) {
            return false;
        }

        $now = now()->getTimestamp();

        if ($now < Value::int($this->state['retry_at'] ?? 0)) {
            return false;
        }

        if (! $this->isCached()) {
            return true;
        }

        return $this->canKeepCopy() && $now >= Value::int($this->state['fetched_at'] ?? 0) + $this->ttl;
    }

    /**
     * Refresh the copy, and log a failure instead of throwing it: the last
     * good copy or the bundled catalog keeps pricing requests.
     */
    public function refreshQuietly(): void
    {
        try {
            // One process at a time: the others go on with the copy they have.
            if ($this->isCached() && ! $this->cache()->add(self::LOCK_KEY, 1, 60)) {
                return;
            }

            $this->refresh();
        } catch (Throwable $throwable) {
            Log::warning("Spectra: {$throwable->getMessage()} Requests are priced with ".($this->version() === null ? 'the bundled catalog.' : 'the last copy.'));
        }
    }

    /**
     * Download the catalog now and keep it as the copy.
     *
     * @return bool Whether its contents changed.
     *
     * @throws RuntimeException When the host can't be reached or doesn't return a pricing catalog.
     */
    public function refresh(): bool
    {
        // Asked for only while the copy is still there, or "not modified" would leave no prices.
        $etag = $this->prices() !== null ? ($this->state['etag'] ?? null) : null;
        $previousVersion = $this->version();

        try {
            $response = Http::withoutAITracking()
                ->withHeaders(['Accept-Encoding' => 'gzip', ...filled($etag) ? ['If-None-Match' => $etag] : []])
                ->connectTimeout($this->timeout)
                ->timeout($this->timeout)
                ->get($this->url)
                ->throw();

            if ($response->status() === 304) {
                $this->saveState([...(array) $this->state, 'fetched_at' => now()->getTimestamp(), 'retry_at' => 0, 'error' => null]);

                return false;
            }

            $json = $response->body();
            $prices = PricingFile::decode($json, $this->url());

            throw_if(PricingFile::countModels($prices) === 0, RuntimeException::class, 'it lists no models.');

            $version = sha1($json);
            $isKept = rescue(fn () => $this->cache()->forever(self::COPY_KEY, ['url' => $this->url, 'version' => $version, 'json' => $json]), rescue: false, report: false);

            // Kept for $ttl seconds, a copy the store can't hold would be downloaded again by every process.
            throw_if($this->isCached() && ! $isKept, RuntimeException::class, "the cache store couldn't keep it.");
        } catch (Throwable $throwable) {
            // The lines after the first are the response's body.
            $reason = Str::of($throwable->getMessage())->before("\n")->replaceMatches(self::URL_WITH_SECRETS, '$1$2')->rtrim(': ')->toString();
            $this->saveState([
                ...(array) $this->state,
                'retry_at' => now()->getTimestamp() + ($this->isCached() ? self::RETRY_CACHED : self::RETRY_LIVE),
                'error' => $reason,
            ]);

            throw new RuntimeException("couldn't load the pricing catalog from {$this->url()}: {$reason}", $throwable->getCode(), previous: $throwable);
        }

        $this->prices = $prices;
        $this->saveState([
            ...$this->describe($version, $prices),
            'etag' => $response->header('ETag'),
            'fetched_at' => now()->getTimestamp(),
            'retry_at' => 0,
            'error' => null,
        ]);

        return $version !== $previousVersion;
    }

    /**
     * Read the stored copy of this URL's catalog: what identifies it, and its
     * decoded contents. Null when the cache lost it or it can't be read.
     *
     * @return array{version: string, prices: array<string, mixed>}|null
     */
    protected function storedCopy(): ?array
    {
        return rescue(function (): ?array {
            $copy = $this->cache()->get(self::COPY_KEY);

            if (! is_array($copy) || ($copy['url'] ?? null) !== $this->url || ! is_string($copy['version'] ?? null)) {
                return null;
            }

            return ['version' => $copy['version'], 'prices' => PricingFile::decode(Value::string($copy['json']), $this->url())];
        }, report: false);
    }

    /**
     * Get the part of the state that says which copy it is about.
     *
     * @param  array<string, mixed>  $prices  The copy's decoded contents.
     * @return array{version: string, generated_at: ?string, models: int}
     */
    protected function describe(string $version, array $prices): array
    {
        return [
            'version' => $version,
            'generated_at' => is_string($prices['generated_at'] ?? null) ? $prices['generated_at'] : null,
            'models' => PricingFile::countModels($prices),
        ];
    }

    /**
     * Read what is known about the copy. A copy of another URL doesn't count.
     */
    protected function loadState(): void
    {
        try {
            $state = $this->cache()->get(self::STATE_KEY);
        } catch (Throwable) {
            $this->isCacheReadable = false;

            return;
        }

        $this->state = is_array($state) && ($state['url'] ?? null) === $this->url ? Value::map($state) : null;
    }

    /**
     * Keep what is known about the copy, in memory too when the cache is unusable.
     *
     * @param  array<string, mixed>  $state
     */
    protected function saveState(array $state): void
    {
        $this->state = [...$state, 'url' => $this->url];

        rescue(fn () => $this->cache()->forever(self::STATE_KEY, $this->state), report: false);
    }

    /**
     * Get the cache store the copy is kept in.
     */
    protected function cache(): Repository
    {
        return Cache::store($this->store);
    }
}

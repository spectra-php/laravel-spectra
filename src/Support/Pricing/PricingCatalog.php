<?php

declare(strict_types=1);

namespace Spectra\Support\Pricing;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;
use Spectra\Pricing\ProviderPricing;
use Throwable;

/**
 * Builds the pricing catalogs and the lookup over them.
 *
 * Prices come from the catalog bundled with the package, or from the newer
 * copy at `spectra.costs.catalog.url` once that was downloaded. With
 * `spectra.costs.catalog.path` set, the models in that file replace the
 * catalog's models with the same id, and the catalog prices everything
 * else. The lookup's index is kept in the cache
 * (`spectra.costs.catalog.index_cache`) and rebuilt when any of them changes.
 */
class PricingCatalog
{
    /** Container key tests bind to read the bundled catalog from another file. */
    public const BUNDLED_PATH = 'spectra.pricing.bundled_path';

    protected const CACHE_KEY = 'spectra:pricing';

    /** Bump when the cached index changes shape. */
    protected const CACHE_VERSION = 2;

    /** @var array<string, true> Warnings already logged this process. */
    protected static array $warned = [];

    /**
     * Get the catalog bundled with the package.
     */
    public static function bundledFile(): PricingFile
    {
        $path = app()->bound(self::BUNDLED_PATH) ? resolve(self::BUNDLED_PATH) : null;

        return is_string($path) && $path !== '' ? new PricingFile($path) : PricingFile::bundled();
    }

    /**
     * Read the bundled catalog from another file (tests). Null restores the package's.
     */
    public static function useBundledFile(?string $path): void
    {
        app()->instance(self::BUNDLED_PATH, $path);

        static::flushCache();
    }

    /**
     * Get the bundled catalogs keyed by provider slug.
     *
     * @return array<string, ProviderPricing>
     */
    public static function bundled(): array
    {
        $catalogs = [];

        foreach (static::bundledFile()->catalogs() as $catalog) {
            $catalogs[$catalog->provider()] = $catalog;
        }

        return $catalogs;
    }

    /**
     * Determine if the file is the catalog bundled with the package.
     */
    public static function isBundledFile(PricingFile $file): bool
    {
        $bundled = realpath(static::bundledFile()->path());

        return $bundled !== false && realpath($file->path()) === $bundled;
    }

    /**
     * Get the app's own pricing file, or null when `spectra.costs.catalog.path` is not set.
     *
     * A relative path is relative to the app's root.
     */
    public static function userFile(): ?PricingFile
    {
        $path = config('spectra.costs.catalog.path');

        if (! is_string($path) || blank($path)) {
            return null;
        }

        return new PricingFile(static::absolutePath($path));
    }

    /**
     * Get the catalogs Spectra bills with before the app's own file: the
     * bundled ones, or the remote copy's when that is as new. A provider the
     * copy doesn't list keeps its bundled catalog, and so does a model the
     * copy lists in a way this version can't read.
     *
     * @param  RemoteCatalog|null  $remote  The remote catalog; null for the configured one.
     * @return array<string, ProviderPricing>
     */
    public static function base(?RemoteCatalog $remote = null): array
    {
        $catalogs = static::bundled();
        $remote ??= RemoteCatalog::fromConfig();

        if (! $remote instanceof RemoteCatalog || ! static::billsWithRemote($remote)) {
            return $catalogs;
        }

        $providers = (array) ($remote->prices()['providers'] ?? []);

        foreach (PricingFile::catalogsFrom($providers, $remote->url()) as $catalog) {
            if ($catalog->models() === []) {
                continue;
            }

            $bundled = $catalogs[$catalog->provider()] ?? null;

            // The copy is written for the newest version. A model this one can't read (a tier added later) keeps its bundled price rather than none.
            $catalogs[$catalog->provider()] = $bundled !== null ? $catalog->fillUnreadableFrom($bundled) : $catalog;
        }

        return $catalogs;
    }

    /**
     * Determine if requests are priced with the remote copy: there is one, and
     * it isn't older than the bundled catalog, as it is right after an update
     * of the package. A copy that doesn't say when it was generated is a
     * catalog of the app's own, and is used.
     */
    public static function billsWithRemote(RemoteCatalog $remote): bool
    {
        if ($remote->version() === null) {
            return false;
        }

        $generatedAt = $remote->generatedAt();
        $bundledAt = rescue(fn () => static::bundledFile()->read()['generated_at'] ?? null, report: false);

        if (blank($generatedAt) || ! is_string($bundledAt) || blank($bundledAt)) {
            return true;
        }

        return rescue(fn () => Date::parse($generatedAt)->greaterThanOrEqualTo(Date::parse($bundledAt)), rescue: false, report: false);
    }

    /**
     * Get the catalogs to price requests with, in the order PricingLookup
     * reads them: Spectra's catalogs, then the app's file, so the file wins
     * for a model id they share.
     *
     * @param  RemoteCatalog|null  $remote  The remote catalog; null for the configured one.
     * @return list<ProviderPricing>
     */
    public static function active(?RemoteCatalog $remote = null): array
    {
        static::warnAboutMovedKeys();

        $base = static::base($remote);
        $file = static::userFile();

        return [...array_values($base), ...($file?->catalogs($base) ?? [])];
    }

    /**
     * Get the lookup over the active catalogs, from the cache when it is on
     * and holds an index built from the same catalogs.
     */
    public static function lookup(): PricingLookup
    {
        $remote = RemoteCatalog::fromConfig();
        static::refreshRemote($remote);

        if (! static::cacheEnabled()) {
            return new PricingLookup(static::active($remote));
        }

        // Read before the index is built: a file replaced meanwhile must not get the index of the old one.
        $files = static::fileVersions();
        $fingerprint = static::fingerprint($files, $remote);

        try {
            $cached = static::cacheStore()->get(self::CACHE_KEY);

            $lookup = is_array($cached) && ($cached['fingerprint'] ?? null) === $fingerprint
                ? PricingLookup::fromIndex($cached['index'] ?? null)
                : null;

            if ($lookup instanceof PricingLookup) {
                return $lookup;
            }
        } catch (Throwable $throwable) {
            static::warnOnce('read', "Spectra: couldn't read the pricing cache ({$throwable->getMessage()}); building the catalog from the pricing files.");

            return new PricingLookup(static::active($remote));
        }

        $lookup = new PricingLookup(static::active($remote));

        try {
            // The remote part is taken again: a remote copy the cache no longer holds was dropped while the index was built.
            // Plain arrays, not the object: a new Laravel 13 app's cache gives no object back.
            static::cacheStore()->forever(self::CACHE_KEY, ['fingerprint' => static::fingerprint($files, $remote), 'index' => $lookup->index()]);
        } catch (Throwable $throwable) {
            static::warnOnce('write', "Spectra: couldn't write the pricing cache ({$throwable->getMessage()}); the catalog is built from the pricing files on every request.");
        }

        return $lookup;
    }

    /**
     * Ask for a newer remote catalog when it is time to.
     *
     * With its cache on, a web request is priced with the copy there is, and
     * the download waits until the response is sent. A queue worker or a
     * command has nobody waiting and no "after the response", so it
     * downloads first. With the cache off, every load asks the host.
     */
    protected static function refreshRemote(?RemoteCatalog $remote): void
    {
        if (! $remote instanceof RemoteCatalog || ! $remote->isDue()) {
            return;
        }

        if (! $remote->isCached() || app()->runningInConsole()) {
            $remote->refreshQuietly();

            return;
        }

        app()->terminating(fn () => $remote->refreshQuietly());
    }

    /**
     * Drop the cached index, so the next lookup reads the pricing files again.
     */
    public static function flushCache(): void
    {
        try {
            static::cacheStore()->forget(self::CACHE_KEY);
        } catch (Throwable) {
            // The store is unreachable; the fingerprint check rebuilds the index when it is back.
        }
    }

    /**
     * Determine if the lookup's index is kept in the cache.
     */
    public static function cacheEnabled(): bool
    {
        return (bool) config('spectra.costs.catalog.index_cache', default: true);
    }

    /**
     * Get the name of the cache store the index and the remote copy are kept
     * in (null: the default store).
     */
    public static function cacheStoreName(): ?string
    {
        $store = config('spectra.costs.catalog.store');

        return is_string($store) && filled($store) ? $store : null;
    }

    /**
     * Get the cache store the index is kept in.
     */
    protected static function cacheStore(): Repository
    {
        return Cache::store(static::cacheStoreName());
    }

    /**
     * Identify the catalogs as they are now, so an edit, a package update or a
     * newer remote copy invalidates the cached index.
     *
     * @param  list<array{string, int|false, int|false}|null>  $files  From {@see fileVersions()}.
     */
    protected static function fingerprint(array $files, ?RemoteCatalog $remote = null): string
    {
        return sha1(serialize([self::CACHE_VERSION, $remote?->version(), ...$files]));
    }

    /**
     * Get the path, modification time and size of the bundled file and the
     * app's own, or null for a file that isn't set.
     *
     * @return list<array{string, int|false, int|false}|null>
     */
    protected static function fileVersions(): array
    {
        $versions = [];

        foreach ([static::bundledFile(), static::userFile()] as $file) {
            $path = $file?->path();

            if ($path === null) {
                $versions[] = null;

                continue;
            }

            clearstatcache(clear_realpath_cache: true, filename: $path);
            $versions[] = [$path, @filemtime($path), @filesize($path)];
        }

        return $versions;
    }

    /**
     * Make a pricing path absolute, relative to the app's root.
     */
    protected static function absolutePath(string $path): string
    {
        return PricingFile::isAbsolutePath($path) ? $path : base_path($path);
    }

    /**
     * Tell an app whose published config sets a pricing key that 5.0 moved
     * that the key is no longer read. Left unsaid, the app's own prices or
     * its cache store would stop applying without a sign.
     */
    protected static function warnAboutMovedKeys(): void
    {
        $moved = array_keys(array_filter([
            'costs.pricing_path' => filled(config('spectra.costs.pricing_path')) && blank(config('spectra.costs.catalog.path')),
            'costs.cache.store' => filled(config('spectra.costs.cache.store')) && blank(config('spectra.costs.catalog.store')),
            'costs.cache.enabled' => config('spectra.costs.cache.enabled') === false && static::cacheEnabled(),
        ]));

        if ($moved !== []) {
            static::warnOnce('moved', 'Spectra: '.Arr::join(Arr::map($moved, fn (string $key): string => "`{$key}`"), ', ', ' and ').' in config/spectra.php '.(count($moved) === 1 ? 'is' : 'are').' no longer read. The pricing settings are in `costs.catalog` since 5.0 (see the upgrade guide).');
        }
    }

    /**
     * Forget which warnings were logged, so a test can expect them again.
     */
    public static function resetWarnings(): void
    {
        static::$warned = [];
    }

    /**
     * Log a warning once per process.
     */
    protected static function warnOnce(string $key, string $message): void
    {
        if (isset(static::$warned[$key])) {
            return;
        }

        static::$warned[$key] = true;

        Log::warning($message);
    }
}

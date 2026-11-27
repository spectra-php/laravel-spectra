<?php

declare(strict_types=1);

namespace Spectra\Support;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Finds the newest stable release of Spectra on Packagist, so the dashboard
 * can say when an update is out. The answer is cached for a day, and a failed
 * check for an hour, so the dashboard asks Packagist at most once a day and a
 * Packagist outage never slows it down. The request sends nothing about the
 * app: it is a plain GET of the package's public release list.
 */
class LatestRelease
{
    public const SOURCE = 'https://repo.packagist.org/p2/spectra-php/laravel-spectra.json';

    protected const PACKAGE = 'spectra-php/laravel-spectra';

    protected const CACHE_KEY = 'spectra:latest-release';

    protected const CHECK_SECONDS = 86400;

    protected const RETRY_SECONDS = 3600;

    protected const TIMEOUT_SECONDS = 5;

    /**
     * Get the newest stable release, such as "v4.3.1", or null when Packagist can't be reached.
     */
    public function version(): ?string
    {
        $cached = rescue(fn () => Cache::get(self::CACHE_KEY), null, report: false);

        if (is_array($cached)) {
            return is_string($cached['version'] ?? null) ? $cached['version'] : null;
        }

        $version = $this->fetch();

        rescue(
            fn () => Cache::put(self::CACHE_KEY, ['version' => $version], $version === null ? self::RETRY_SECONDS : self::CHECK_SECONDS),
            report: false,
        );

        return $version;
    }

    /**
     * Determine if a release newer than the installed version is out.
     *
     * A development install ("dev-main", "4.x-dev") has no release to compare with, so it never has an update.
     */
    public function isNewerThan(string $installed): bool
    {
        $installedVersion = ltrim($installed, 'vV');

        if (! Str::isMatch('/^\d+\.\d+\.\d+$/', $installedVersion)) {
            return false;
        }

        $latest = $this->version();

        return $latest !== null && version_compare(ltrim($latest, 'vV'), $installedVersion, '>');
    }

    /**
     * Download the release list and pick the newest stable release.
     */
    protected function fetch(): ?string
    {
        $response = rescue(fn () => Http::timeout(self::TIMEOUT_SECONDS)->get(self::SOURCE), null, report: false);

        if (! $response instanceof Response || $response->failed()) {
            return null;
        }

        $packages = $response->json('packages');
        $releases = is_array($packages) ? ($packages[self::PACKAGE] ?? null) : null;

        if (! is_array($releases)) {
            return null;
        }

        $newest = null;

        foreach ($releases as $release) {
            if (! is_array($release)) {
                continue;
            }

            $version = $release['version'] ?? null;
            $normalized = $release['version_normalized'] ?? null;

            // A stable release normalizes to four numbers; a beta or RC carries a suffix ("5.0.0.0-beta1").
            if (! is_string($version) || ! is_string($normalized) || ! Str::isMatch('/^\d+\.\d+\.\d+\.\d+$/', $normalized)) {
                continue;
            }

            if ($newest === null || version_compare($normalized, $newest['normalized'], '>')) {
                $newest = ['version' => $version, 'normalized' => $normalized];
            }
        }

        return $newest['version'] ?? null;
    }
}

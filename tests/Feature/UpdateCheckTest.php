<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Spectra\Support\LatestRelease;

/**
 * The dashboard's update check: the newest stable release on Packagist,
 * cached for a day, compared with the installed version.
 */
/**
 * Build Packagist's release list from tag => normalized version pairs.
 *
 * @param  array<string, string>  $versions
 */
function packagistReleases(array $versions): array
{
    return ['packages' => ['spectra-php/laravel-spectra' => collect($versions)
        ->map(fn (string $normalized, string $version) => ['version' => $version, 'version_normalized' => $normalized])
        ->values()
        ->all(),
    ]];
}

beforeEach(function () {
    Gate::define('viewSpectra', fn ($user = null) => true);
});

it('reports the newest stable release and skips pre-releases', function () {
    Http::fake([LatestRelease::SOURCE => Http::response(packagistReleases(['v5.0.0-beta1' => '5.0.0.0-beta1', 'v4.10.0' => '4.10.0.0', 'v4.9.2' => '4.9.2.0']))]);

    $latestRelease = app(LatestRelease::class);

    expect($latestRelease->version())->toBe('v4.10.0')
        ->and($latestRelease->isNewerThan('v4.9.2'))->toBeTrue();
});

it('reports no update when the installed version is the newest release', function () {
    Http::fake([LatestRelease::SOURCE => Http::response(packagistReleases(['v4.3.1' => '4.3.1.0', 'v4.3.0' => '4.3.0.0']))]);

    expect(app(LatestRelease::class)->isNewerThan('v4.3.1'))->toBeFalse();
});

it('never reports an update for a development install', function () {
    Http::fake([LatestRelease::SOURCE => Http::response(packagistReleases(['v4.3.1' => '4.3.1.0']))]);

    expect(app(LatestRelease::class)->isNewerThan('dev-main'))->toBeFalse();
});

it('asks packagist at most once a day', function () {
    Http::fake([LatestRelease::SOURCE => Http::response(packagistReleases(['v4.3.1' => '4.3.1.0']))]);

    app(LatestRelease::class)->version();
    $this->travel(23)->hours();
    app(LatestRelease::class)->version();
    $this->travel(2)->hours();
    app(LatestRelease::class)->version();

    Http::assertSentCount(2);
});

it('tries again an hour after packagist fails', function () {
    Http::fake([LatestRelease::SOURCE => Http::sequence()
        ->push('', 503)
        ->push(packagistReleases(['v4.3.1' => '4.3.1.0'])),
    ]);

    $first = app(LatestRelease::class)->version();
    $this->travel(30)->minutes();
    $cached = app(LatestRelease::class)->version();
    $this->travel(31)->minutes();
    $retried = app(LatestRelease::class)->version();

    expect($first)->toBeNull()
        ->and($cached)->toBeNull()
        ->and($retried)->toBe('v4.3.1');
});

it('answers the dashboard with the newest release', function () {
    Http::fake([LatestRelease::SOURCE => Http::response(packagistReleases(['v4.3.1' => '4.3.1.0']))]);

    $this->getJson('/spectra/api/version')
        ->assertOk()
        ->assertJsonPath('latest', 'v4.3.1');
});

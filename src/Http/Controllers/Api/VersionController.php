<?php

declare(strict_types=1);

namespace Spectra\Http\Controllers\Api;

use Spectra\Data\Responses\VersionResponse;
use Spectra\Support\DashboardAssets;
use Spectra\Support\LatestRelease;

/**
 * GET /api/version: the newest release, and whether it is newer than the
 * installed version.
 */
class VersionController extends BaseApiController
{
    /**
     * Get the newest release and whether it is an update.
     */
    public function __invoke(LatestRelease $latestRelease): VersionResponse
    {
        return new VersionResponse(
            latest: $latestRelease->version(),
            update_available: $latestRelease->isNewerThan(DashboardAssets::version()),
        );
    }
}

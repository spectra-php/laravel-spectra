<?php

declare(strict_types=1);

namespace Spectra\Http\Controllers\Api\Playground;

use Illuminate\Support\Collection;
use Spectra\Actions\Playground\GetPlaygroundGroups;
use Spectra\Data\Responses\PlaygroundResponse;
use Spectra\Http\Controllers\Api\BaseApiController;
use Spectra\Support\Playground\PlaygroundAccess;

/**
 * GET /api/playground: whether the Playground is on and open to this user, and
 * the latest requests sent from it when it is. Anyone who may view the dashboard
 * sees the first two, so the screen can say how to turn it on.
 */
class PlaygroundController extends BaseApiController
{
    /**
     * Get the Playground's start screen.
     */
    public function __invoke(GetPlaygroundGroups $getPlaygroundGroups): PlaygroundResponse
    {
        $isAllowed = PlaygroundAccess::allowed();

        return new PlaygroundResponse(
            enabled: PlaygroundAccess::enabled(),
            allowed: $isAllowed,
            groups: $isAllowed ? $getPlaygroundGroups() : new Collection,
        );
    }
}

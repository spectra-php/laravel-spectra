<?php

declare(strict_types=1);

namespace Spectra\Http\Controllers\Api;

use InvalidArgumentException;
use Spectra\Actions\Judges\GetJudges;
use Spectra\Data\Responses\JudgesResponse;

/**
 * GET /api/judges: the configured judges with what each did and spent today.
 * A misconfigured judge is reported, not a 500.
 */
class JudgesController extends BaseApiController
{
    /**
     * Get every judge.
     */
    public function __invoke(GetJudges $getJudges): JudgesResponse
    {
        try {
            return new JudgesResponse(judges: $getJudges());
        } catch (InvalidArgumentException $invalidArgumentException) {
            return new JudgesResponse(judges: [], error: $invalidArgumentException->getMessage());
        }
    }
}

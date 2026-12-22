<?php

declare(strict_types=1);

namespace Spectra\Http\Controllers\Api;

use Illuminate\Http\Request;
use Spectra\Actions\Trackables\GetTrackableRequestsByDate;
use Spectra\Data\Responses\RequestsByDateResponse;
use Spectra\Support\DateRange;

/**
 * GET /api/trackables/view/{id}/requests-by-date: requests per day for one
 * trackable, for the detail screen's chart.
 */
class TrackableRequestsByDateController extends BaseApiController
{
    /**
     * Get one trackable's request count per day for the selected period.
     */
    public function __invoke(
        Request $request,
        string $id,
        GetTrackableRequestsByDate $getTrackableRequestsByDate,
    ): RequestsByDateResponse {
        $type = $request->input('type');

        abort_unless(is_string($type) && filled($type), 400, 'Missing type parameter.');

        $dateRange = DateRange::fromRequest($request);

        return new RequestsByDateResponse(requests_by_date: $getTrackableRequestsByDate($type, $id, $dateRange));
    }
}

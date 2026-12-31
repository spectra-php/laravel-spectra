<?php

declare(strict_types=1);

namespace Spectra\Http\Controllers\Dashboards;

use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Spectra\Actions\Dashboards\BuildDashboard;
use Spectra\Data\Responses\DashboardResponse;
use Spectra\Enums\DashboardPeriod;
use Spectra\Models\SpectraDashboard;
use Spectra\Support\Dashboards\DashboardAccess;
use Spectra\Support\Dashboards\DashboardScope;
use Spectra\Support\Dashboards\DashboardViewer;
use Spectra\Support\Value;

/**
 * GET /dashboards/{id}/data: a shared dashboard's widgets with their data. It is
 * not behind `viewSpectra`, because its viewers aren't dashboard users. The
 * trackable comes from the logged-in viewer and the saved dashboard, never from
 * the request, and the period is the only input.
 */
class DashboardDataController
{
    /**
     * Get the dashboard's data for the trackable the viewer may see.
     */
    public function __invoke(
        string $id,
        Request $request,
        #[CurrentUser] ?Authenticatable $user,
        DashboardViewer $viewer,
        BuildDashboard $buildDashboard,
    ): DashboardResponse {
        abort_unless(DashboardAccess::enabled(), 404);

        $input = $request->validate([
            'period' => ['nullable', Rule::enum(DashboardPeriod::class)],
        ]);

        $dashboard = SpectraDashboard::query()->where('is_active', '=', value: true)->findOrFail($id);
        $scope = $viewer->scope($dashboard, $user);

        abort_if(! $scope instanceof DashboardScope, 403);

        return $buildDashboard($dashboard, $scope->trackable, Value::stringOrNull($input['period'] ?? null) ?? $dashboard->default_period);
    }
}

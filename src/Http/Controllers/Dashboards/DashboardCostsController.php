<?php

declare(strict_types=1);

namespace Spectra\Http\Controllers\Dashboards;

use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Spectra\Actions\Dashboards\Sections\GetDashboardCosts;
use Spectra\Data\Responses\DashboardCostsResponse;
use Spectra\Enums\DashboardPeriod;
use Spectra\Enums\DashboardSection;
use Spectra\Models\SpectraDashboard;
use Spectra\Support\Dashboards\DashboardAccess;
use Spectra\Support\Dashboards\DashboardScope;
use Spectra\Support\Dashboards\DashboardViewer;
use Spectra\Support\DateRange;
use Spectra\Support\Value;

/**
 * GET /dashboards/{id}/data/costs: the viewer's spend, on a dashboard that shows costs. Not behind `viewSpectra`, because its
 * viewers aren't dashboard users. The scope comes only from the saved dashboard
 * and the logged-in viewer, never from the request.
 */
class DashboardCostsController
{
    /**
     * Get the viewer's total and breakdowns.
     */
    public function __invoke(string $id, Request $request, #[CurrentUser] ?Authenticatable $user, DashboardViewer $viewer, GetDashboardCosts $getCosts): DashboardCostsResponse
    {
        abort_unless(DashboardAccess::enabled(), 404);

        $input = $request->validate(['period' => ['nullable', Rule::enum(DashboardPeriod::class)]]);

        $dashboard = SpectraDashboard::query()->where('is_active', '=', value: true)->findOrFail($id);
        $scope = $viewer->scope($dashboard, $user);

        abort_if(! $scope instanceof DashboardScope, 403);
        abort_unless($dashboard->hasSection(DashboardSection::Costs), 404);

        return $getCosts($scope, DateRange::forPeriod(Value::stringOrNull($input['period'] ?? null) ?? $dashboard->default_period));
    }
}

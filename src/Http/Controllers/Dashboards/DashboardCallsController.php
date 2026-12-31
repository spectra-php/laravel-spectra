<?php

declare(strict_types=1);

namespace Spectra\Http\Controllers\Dashboards;

use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Spectra\Actions\Dashboards\Sections\GetDashboardCalls;
use Spectra\Data\Responses\DashboardPageResponse;
use Spectra\Enums\DashboardPeriod;
use Spectra\Enums\DashboardSection;
use Spectra\Models\SpectraDashboard;
use Spectra\Support\Dashboards\DashboardAccess;
use Spectra\Support\Dashboards\DashboardScope;
use Spectra\Support\Dashboards\DashboardViewer;
use Spectra\Support\DateRange;
use Spectra\Support\Value;

/**
 * GET /dashboards/{id}/data/requests: the viewer's calls. Not behind `viewSpectra`, because its
 * viewers aren't dashboard users. The scope comes only from the saved dashboard
 * and the logged-in viewer, never from the request.
 */
class DashboardCallsController
{
    /**
     * Get one page of the viewer's calls.
     */
    public function __invoke(string $id, Request $request, #[CurrentUser] ?Authenticatable $user, DashboardViewer $viewer, GetDashboardCalls $getCalls): DashboardPageResponse
    {
        abort_unless(DashboardAccess::enabled(), 404);

        $input = $request->validate(['period' => ['nullable', Rule::enum(DashboardPeriod::class)]]);

        $dashboard = SpectraDashboard::query()->where('is_active', '=', value: true)->findOrFail($id);
        $scope = $viewer->scope($dashboard, $user);

        abort_if(! $scope instanceof DashboardScope, 403);
        abort_unless($dashboard->hasSection(DashboardSection::Requests), 404);

        return $getCalls($scope, DateRange::forPeriod(Value::stringOrNull($input['period'] ?? null) ?? $dashboard->default_period), $dashboard->show_messages);
    }
}

<?php

declare(strict_types=1);

namespace Spectra\Http\Controllers\Dashboards;

use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Spectra\Actions\Dashboards\Sections\GetDashboardConversations;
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
 * GET /dashboards/{id}/data/conversations: the viewer's conversations. Not behind `viewSpectra`, because its
 * viewers aren't dashboard users. The scope comes only from the saved dashboard
 * and the logged-in viewer, never from the request.
 */
class DashboardConversationsController
{
    /**
     * Get one page of the viewer's conversations.
     */
    public function __invoke(string $id, Request $request, #[CurrentUser] ?Authenticatable $user, DashboardViewer $viewer, GetDashboardConversations $getConversations): DashboardPageResponse
    {
        abort_unless(DashboardAccess::enabled(), 404);

        $input = $request->validate(['period' => ['nullable', Rule::enum(DashboardPeriod::class)]]);

        $dashboard = SpectraDashboard::query()->where('is_active', '=', value: true)->findOrFail($id);
        $scope = $viewer->scope($dashboard, $user);

        abort_if(! $scope instanceof DashboardScope, 403);
        abort_unless($dashboard->hasSection(DashboardSection::Conversations), 404);

        return $getConversations($scope, DateRange::forPeriod(Value::stringOrNull($input['period'] ?? null) ?? $dashboard->default_period), $dashboard->showsCosts());
    }
}

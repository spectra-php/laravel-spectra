<?php

declare(strict_types=1);

namespace Spectra\Http\Controllers\Dashboards;

use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Spectra\Actions\Dashboards\Sections\GetDashboardCallMessages;
use Spectra\Data\Responses\DashboardCallMessagesResponse;
use Spectra\Enums\DashboardSection;
use Spectra\Models\SpectraDashboard;
use Spectra\Support\Dashboards\DashboardAccess;
use Spectra\Support\Dashboards\DashboardScope;
use Spectra\Support\Dashboards\DashboardViewer;

/**
 * GET /dashboards/{id}/data/requests/{requestId}: what one of the viewer's calls said, on a dashboard that shows messages. Not behind `viewSpectra`, because its
 * viewers aren't dashboard users. The scope comes only from the saved dashboard
 * and the logged-in viewer, never from the request.
 */
class DashboardCallMessagesController
{
    /**
     * Get the call's message and reply.
     */
    public function __invoke(string $id, string $requestId, Request $request, #[CurrentUser] ?Authenticatable $user, DashboardViewer $viewer, GetDashboardCallMessages $getMessages): DashboardCallMessagesResponse
    {
        abort_unless(DashboardAccess::enabled(), 404);

        $dashboard = SpectraDashboard::query()->where('is_active', '=', value: true)->findOrFail($id);
        $scope = $viewer->scope($dashboard, $user);

        abort_if(! $scope instanceof DashboardScope, 403);
        abort_unless($dashboard->hasSection(DashboardSection::Requests), 404);

        abort_unless($dashboard->show_messages, 404);

        $messages = $getMessages($scope, $requestId);

        abort_if(! $messages instanceof DashboardCallMessagesResponse, 404);

        return $messages;
    }
}

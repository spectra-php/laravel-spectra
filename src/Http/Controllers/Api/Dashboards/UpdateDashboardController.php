<?php

declare(strict_types=1);

namespace Spectra\Http\Controllers\Api\Dashboards;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Spectra\Enums\DashboardPeriod;
use Spectra\Enums\DashboardSection;
use Spectra\Enums\DashboardWidget;
use Spectra\Http\Controllers\Api\BaseApiController;
use Spectra\Models\SpectraDashboard;
use Spectra\Support\Dashboards\DashboardAccess;
use Spectra\Support\Dashboards\DashboardTrackables;
use Spectra\Support\Value;

/**
 * PUT /api/dashboards/{id}: change a saved shared dashboard. The type must be an Eloquent model, and
 * a given id must exist, so a typo can't save a page nobody can open.
 */
class UpdateDashboardController extends BaseApiController
{
    /**
     * Validate the dashboard and save the changes.
     */
    public function __invoke(string $id, Request $request, DashboardTrackables $trackables): JsonResponse
    {
        abort_unless(DashboardAccess::allowed(), 403);

        $dashboard = SpectraDashboard::query()->findOrFail($id);

        $input = Value::map($request->validate([
            'name' => ['required', 'string', 'max:255'],
            'trackable_type' => ['required', 'string', 'max:255'],
            'trackable_id' => ['required', 'string', 'max:255'],
            'widgets' => ['required', 'array', 'min:1'],
            'widgets.*' => ['required', 'array:type,size'],
            'widgets.*.type' => ['required', 'distinct', Rule::enum(DashboardWidget::class)],
            'widgets.*.size' => ['required', 'in:full,half'],
            'default_period' => ['required', Rule::enum(DashboardPeriod::class)],
            'sections' => ['sometimes', 'array'],
            'sections.*' => ['distinct', Rule::enum(DashboardSection::class)],
            'show_messages' => ['sometimes', 'boolean'],
            'is_active' => ['required', 'boolean'],
        ]));

        $class = $trackables->classFor(Value::string($input['trackable_type']));

        if ($class === null) {
            throw ValidationException::withMessages(['trackable_type' => 'This trackable type is not an Eloquent model.']);
        }

        // Viewers are matched on the morph class, which isn't the class name on an app with a morph map.
        $input['trackable_type'] = (new $class)->getMorphClass();

        if (! $trackables->find($input['trackable_type'], Value::string($input['trackable_id'])) instanceof Model) {
            throw ValidationException::withMessages(['trackable_id' => 'No trackable of this type has this id.']);
        }

        $dashboard->update($input);

        return response()->json(['id' => $dashboard->id]);
    }
}

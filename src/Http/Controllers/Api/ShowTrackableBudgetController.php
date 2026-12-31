<?php

declare(strict_types=1);

namespace Spectra\Http\Controllers\Api;

use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Spectra\Data\Responses\TrackableBudgetResponse;
use Spectra\Models\SpectraBudget;
use Spectra\Support\Budget\BudgetAccess;
use Spectra\Support\Budget\TrackableBudgets;

/**
 * GET /api/trackables/view/{id}/budget: the budget card on a trackable's
 * page. Anyone who can view the dashboard sees it; `can_manage` says whether
 * they may change it.
 */
class ShowTrackableBudgetController extends BaseApiController
{
    /**
     * Get the trackable's budget with what has been used against each limit.
     */
    public function __invoke(Request $request, string $id, TrackableBudgets $budgets): TrackableBudgetResponse
    {
        $request->validate(['type' => ['required', 'string', 'max:255']]);

        $type = $request->string('type')->toString();

        $budget = $budgets->find($type, $id);

        return TrackableBudgetResponse::fromBudget(
            $budget,
            $budget instanceof SpectraBudget ? $budgets->limits($budget) : new Collection,
            BudgetAccess::allowed(),
        );
    }
}

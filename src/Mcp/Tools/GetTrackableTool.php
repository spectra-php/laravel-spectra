<?php

declare(strict_types=1);

namespace Spectra\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Spectra\Actions\Trackables\GetTrackableDetails;
use Spectra\Data\Responses\TrackableBudgetResponse;
use Spectra\Models\SpectraBudget;
use Spectra\Support\Budget\TrackableBudgets;
use Spectra\Support\Value;

/**
 * One trackable (usually a user or a team): its usage, cost, models,
 * latest calls and budget, as the dashboard's trackable page shows them.
 */
#[Name(value: 'get-trackable')]
#[Description(value: "Get one user's (or other trackable's) AI usage in a period: calls, tokens, cost per day, models and providers used, latest calls, and their budget with what has been used against each limit.")]
#[IsReadOnly]
#[IsIdempotent]
class GetTrackableTool extends SpectraTool
{
    /**
     * Get the tool's inputs.
     *
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'trackable_type' => $schema->string()->description('The trackable\'s morph class, such as App\\Models\\User.')->required(),
            'trackable_id' => $schema->string()->description("The trackable's id.")->required(),
            ...$this->periodSchema($schema),
        ];
    }

    /**
     * Get the trackable's usage, latest calls and budget.
     */
    public function handle(Request $request, GetTrackableDetails $getTrackableDetails, TrackableBudgets $budgets): ResponseFactory
    {
        $request->validate([
            ...$this->periodRules(),
            'trackable_type' => ['required', 'string', 'max:255'],
            'trackable_id' => ['required', 'string', 'max:255'],
        ]);

        $type = Value::string($request->get('trackable_type'));
        $id = Value::string($request->get('trackable_id'));
        $dateRange = $this->dateRange($request);
        $details = $getTrackableDetails($type, $id, $dateRange);
        $budget = $budgets->find($type, $id);

        return Response::structured([
            'range' => $this->describeRange($dateRange),
            'currency' => Value::string(config('spectra.costs.currency', 'USD')),
            ...$details->trackable,
            'total_cost' => $this->cost(Value::float($details->trackable['total_cost'] ?? 0)),
            'latest_requests' => $details->requests->toArray(),
            // Whether the dashboard user may change the budget is the dashboard's question, not the agent's.
            'budget' => Arr::except(
                TrackableBudgetResponse::fromBudget($budget, $budget instanceof SpectraBudget ? $budgets->limits($budget) : new Collection, canManage: false)->toArray(),
                'can_manage',
            ),
            'note' => 'Costs are in cents of the currency above: total_cost and each cost by date, model and provider cover successful calls only.',
        ]);
    }
}

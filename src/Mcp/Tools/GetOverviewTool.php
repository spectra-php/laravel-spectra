<?php

declare(strict_types=1);

namespace Spectra\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Spectra\Actions\Stats\GetOverviewStats;
use Spectra\Actions\Stats\GetTopModels;
use Spectra\Actions\Stats\GetUnpricedRequests;
use Spectra\Support\Value;

/**
 * The period at a glance, as the dashboard's overview shows it: calls,
 * tokens, cost, latency, the most used models and the models without a price.
 */
#[Name(value: 'get-overview')]
#[Description(value: 'Get a period at a glance: the number of AI calls, tokens, cost and average latency, the most used models, and the models that have no price (their calls are recorded at 0).')]
#[IsReadOnly]
#[IsIdempotent]
class GetOverviewTool extends SpectraTool
{
    /**
     * Get the tool's inputs.
     *
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return $this->periodSchema($schema);
    }

    /**
     * Get the period's totals, top models and unpriced models.
     */
    public function handle(
        Request $request,
        GetOverviewStats $getOverviewStats,
        GetTopModels $getTopModels,
        GetUnpricedRequests $getUnpricedRequests,
    ): ResponseFactory {
        $request->validate($this->periodRules());

        $dateRange = $this->dateRange($request);
        $layout = Value::string(config('spectra.dashboard.layout', 'full'));
        $stats = $getOverviewStats($dateRange, $layout);

        return Response::structured([
            'range' => $this->describeRange($dateRange),
            'currency' => Value::string(config('spectra.costs.currency', 'USD')),
            ...$stats->toArray(),
            'total_cost' => $this->cost($stats->total_cost_in_cents),
            'top_models' => $getTopModels($dateRange, $layout)->toArray(),
            'unpriced' => $getUnpricedRequests($dateRange, $layout)->toArray(),
        ]);
    }
}

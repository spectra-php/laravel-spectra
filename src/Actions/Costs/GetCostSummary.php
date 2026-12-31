<?php

declare(strict_types=1);

namespace Spectra\Actions\Costs;

use Spectra\Actions\Trackables\ResolveTrackableMetadata;
use Spectra\Data\CostSummary;
use Spectra\Models\SpectraRequest;
use Spectra\Support\DateRange;
use Spectra\Support\Pricing\PricingLookup;
use Spectra\Support\Query\RequestAggregateQuery;
use Spectra\Support\Value;

/**
 * What was spent in a period, narrowed to a model, a trackable or a tag, and
 * optionally broken down by model, provider, trackable, day or month. It
 * answers the MCP server's cost questions ("how much did we spend in
 * September?") with the dashboard's numbers: counts include failed calls,
 * cost covers successful ones only.
 */
class GetCostSummary
{
    /** The breakdowns a summary can have. */
    public const GROUPS = ['model', 'provider', 'trackable', 'day', 'month'];

    /**
     * Create a new get cost summary action instance.
     */
    public function __construct(
        private readonly PricingLookup $pricingLookup,
        private readonly ResolveTrackableMetadata $resolveMetadata,
    ) {}

    /**
     * Get the cost, request counts and the optional breakdown for the filters.
     *
     * @param  string|null  $groupBy  One of GROUPS, or null for the totals alone.
     * @param  int  $limit  The most groups returned for model, provider and trackable, most expensive first.
     */
    public function __invoke(
        DateRange $dateRange,
        ?string $model = null,
        ?string $provider = null,
        ?string $trackableType = null,
        ?string $trackableId = null,
        ?string $tag = null,
        ?string $groupBy = null,
        int $limit = 20,
    ): CostSummary {
        $totals = $this->query($dateRange, $model, $provider, $trackableType, $trackableId, $tag)
            ->countAs('requests')
            ->failedCount('failed_requests')
            ->successfulCost('cost')
            ->first();

        return new CostSummary(
            cost_in_cents: Value::float($totals->cost ?? 0.0),
            requests: Value::int($totals->requests ?? 0),
            failed_requests: Value::int($totals->failed_requests ?? 0),
            unpriced_requests: $this->unpricedCount($dateRange, $model, $provider, $trackableType, $trackableId, $tag),
            groups: in_array($groupBy, self::GROUPS, strict: true)
                ? $this->groups($groupBy, $limit, $dateRange, $model, $provider, $trackableType, $trackableId, $tag)
                : [],
        );
    }

    /**
     * Start a query over the filters: on the daily stats unless a tag needs individual calls.
     */
    private function query(
        DateRange $dateRange,
        ?string $model,
        ?string $provider,
        ?string $trackableType,
        ?string $trackableId,
        ?string $tag,
    ): RequestAggregateQuery {
        $query = $tag === null
            ? RequestAggregateQuery::fromRollups($dateRange)
            : RequestAggregateQuery::make($dateRange)->forTag($tag);

        if ($model !== null) {
            $query->forModel($model, $provider);
        } elseif ($provider !== null) {
            $query->forProvider($provider);
        }

        if ($trackableType !== null && $trackableId !== null) {
            $query->forTrackable($trackableType, $trackableId);
        }

        return $query;
    }

    /**
     * Count the successful $0 calls of models the catalog has no price for.
     */
    private function unpricedCount(
        DateRange $dateRange,
        ?string $model,
        ?string $provider,
        ?string $trackableType,
        ?string $trackableId,
        ?string $tag,
    ): int {
        return Value::int($this->query($dateRange, $model, $provider, $trackableType, $trackableId, $tag)
            ->successfulOnly()
            ->groupByColumns('provider', 'model')
            ->countAs()
            ->withoutCost()
            ->get()
            ->filter(fn (SpectraRequest $row): bool => $this->pricingLookup->isUnpriced($row->provider, $row->model))
            ->sum('count'));
    }

    /**
     * Get one row per group, most expensive first, or in date order for days and months.
     *
     * @return list<array<string, mixed>>
     */
    private function groups(
        string $groupBy,
        int $limit,
        DateRange $dateRange,
        ?string $model,
        ?string $provider,
        ?string $trackableType,
        ?string $trackableId,
        ?string $tag,
    ): array {
        $query = $this->query($dateRange, $model, $provider, $trackableType, $trackableId, $tag);

        match ($groupBy) {
            'model' => $query->groupByColumns('provider', 'model'),
            'provider' => $query->groupByColumns('provider'),
            // Type and id together: ids alone collide across trackable types.
            'trackable' => $query->withTrackable()->groupByColumns('trackable_type', 'trackable_id'),
            'day' => $query->byDate(),
            default => $query->byMonth(),
        };

        $query->countAs('requests')->successfulCost('cost');

        if (! in_array($groupBy, ['day', 'month'], strict: true)) {
            $query->orderByDesc('cost')->limit($limit);
        }

        $rows = $query->get();
        $names = $groupBy === 'trackable' ? ($this->resolveMetadata)($rows) : [];

        return array_values($rows->map(fn (SpectraRequest $row): array => [
            ...$this->groupKey($groupBy, $row, $names),
            'requests' => $row->requests,
            'cost_in_cents' => $row->cost,
        ])->all());
    }

    /**
     * Get the fields that name a group's row.
     *
     * @param  array<string, array<string, mixed>>  $names
     * @return array<string, mixed>
     */
    private function groupKey(string $groupBy, SpectraRequest $row, array $names): array
    {
        return match ($groupBy) {
            'model' => ['provider' => $row->provider, 'model' => $row->model],
            'provider' => ['provider' => $row->provider],
            'trackable' => [
                'trackable_type' => $row->trackable_type,
                'trackable_id' => Value::string($row->trackable_id),
                'name' => $names["{$row->trackable_type}:{$row->trackable_id}"]['name'] ?? null,
            ],
            'day' => ['date' => Value::string($row->getAttribute('date'))],
            default => ['month' => Value::string($row->getAttribute('month'))],
        };
    }
}

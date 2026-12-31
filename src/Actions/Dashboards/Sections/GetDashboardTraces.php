<?php

declare(strict_types=1);

namespace Spectra\Actions\Dashboards\Sections;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Date;
use Spectra\Data\Responses\DashboardPageResponse;
use Spectra\Models\SpectraRequest;
use Spectra\Support\Dashboards\DashboardScope;
use Spectra\Support\DateRange;
use Spectra\Support\Query\DurationSql;
use Spectra\Support\Value;
use stdClass;

/**
 * The trackable's traces for a shared dashboard, newest first: only those whose
 * every call is theirs, and without the origin, which names the app's routes and
 * jobs.
 */
class GetDashboardTraces
{
    /** ISO 8601 with milliseconds, as the screen reads it. */
    private const string ISO_MILLISECONDS = 'Y-m-d\\TH:i:s.vP';

    /**
     * Get one page of the trackable's traces in the date range.
     */
    public function __invoke(DashboardScope $scope, DateRange $dateRange, bool $showCosts): DashboardPageResponse
    {
        $paginated = $scope->withoutShared($scope->calls($dateRange)->whereNotNull('trace_id'), 'trace_id')->toBase()
            ->select('trace_id')
            ->selectRaw('COUNT(*) as requests')
            ->selectRaw(DashboardScope::FAILED_SQL.' as failed')
            ->selectRaw(DashboardScope::COST_SQL.' as cost')
            ->selectRaw(DashboardScope::TOKENS_SQL.' as tokens')
            ->selectRaw('MIN(COALESCE(started_at, created_at)) as first_started_at')
            ->groupBy('trace_id')
            ->latest('first_started_at')
            ->orderBy('trace_id')
            ->paginate(25);

        /** @var array<int, stdClass> $traces */
        $traces = $paginated->items();

        $calls = $scope->calls()->whereIn('trace_id', array_map(fn (stdClass $trace): string => Value::string($trace->trace_id), $traces));

        $durations = $calls->clone()->toBase()
            ->select('trace_id')
            ->selectRaw(DurationSql::ofCalls($calls->getModel()->getConnection()->getDriverName()).' as duration_ms')
            ->groupBy('trace_id')
            ->pluck('duration_ms', 'trace_id');

        $models = $calls->clone()
            ->select(['trace_id', 'provider', 'model'])
            ->distinct()
            ->get()
            ->groupBy(fn (SpectraRequest $call): string => (string) $call->trace_id);

        return new DashboardPageResponse(
            data: array_map(fn (stdClass $trace): array => [
                'trace_id' => Value::string($trace->trace_id),
                'request_count' => Value::int($trace->requests),
                'failed_count' => Value::int($trace->failed),
                'total_cost_in_cents' => $showCosts ? Value::float($trace->cost) : null,
                'total_tokens' => Value::int($trace->tokens),
                'started_at' => Date::parse(Value::string($trace->first_started_at))->format(self::ISO_MILLISECONDS),
                'duration_ms' => (int) round(Value::float($durations->get(Value::string($trace->trace_id), 0))),
                'models' => $models->get(Value::string($trace->trace_id), new Collection)
                    ->map(fn (SpectraRequest $call): array => ['provider' => $call->provider, 'model' => $call->model])
                    ->values()
                    ->all(),
            ], $traces),
            current_page: $paginated->currentPage(),
            last_page: $paginated->lastPage(),
            total: $paginated->total(),
        );
    }
}

<?php

declare(strict_types=1);

namespace Spectra\Actions\Dashboards;

use Illuminate\Support\Collection;
use Spectra\Data\ModelPerformance;
use Spectra\Support\Dashboards\DashboardScope;
use Spectra\Support\DateRange;
use Spectra\Support\Query\Percentiles;
use Spectra\Support\Value;
use stdClass;

/**
 * How the trackable's most used models performed on a shared dashboard: failures
 * over every call, latency percentiles over its latest successful ones, up to a
 * limit; `sampled` says when that was fewer than all of them.
 */
class GetDashboardPerformance
{
    /** Models listed. */
    private const int LIMIT = 10;

    /** How many of a model's latest successful calls its percentiles read. */
    private const int SAMPLE = 2000;

    /**
     * Create a new get dashboard performance action instance.
     */
    public function __construct(
        private readonly Percentiles $percentiles,
    ) {}

    /**
     * Get one row per model in the date range, most used first.
     *
     * @return Collection<int, ModelPerformance>
     */
    public function __invoke(DashboardScope $scope, DateRange $dateRange): Collection
    {
        return $scope->calls($dateRange)->toBase()
            ->select('provider', 'model')
            ->selectRaw('COUNT(*) as requests')
            ->selectRaw(DashboardScope::FAILED_SQL.' as failed')
            ->groupBy('provider', 'model')
            ->orderByDesc('requests')
            ->limit(self::LIMIT)
            ->get()
            ->map(function (stdClass $row) use ($scope, $dateRange): ModelPerformance {
                // Ranking a percentile in SQL sorts all of the model's calls each time.
                $calls = $scope->calls($dateRange)->successful()->toBase()
                    ->where('provider', $row->provider)
                    ->where('model', $row->model)
                    ->latest()
                    ->limit(self::SAMPLE)
                    ->get(['latency_ms', 'time_to_first_token_ms', 'is_streaming']);

                $latency = $this->percentiles->ofValues($calls->whereNotNull('latency_ms')->map(fn (stdClass $call): float => Value::float($call->latency_ms))->all());
                $firstToken = $this->percentiles->ofValues(
                    $calls->filter(fn (stdClass $call): bool => (bool) $call->is_streaming)->whereNotNull('time_to_first_token_ms')->map(fn (stdClass $call): float => Value::float($call->time_to_first_token_ms))->all(),
                    [50],
                );
                $requests = Value::int($row->requests);
                $failed = Value::int($row->failed);

                return new ModelPerformance(
                    provider: Value::string($row->provider),
                    model: Value::string($row->model),
                    request_count: $requests,
                    failed_count: $failed,
                    error_rate: $requests > 0 ? round($failed / $requests, 4) : 0.0,
                    latency_p50: $latency['p50'],
                    latency_p95: $latency['p95'],
                    latency_p99: $latency['p99'],
                    ttft_p50: $firstToken['p50'],
                    sampled: $calls->count() === self::SAMPLE,
                );
            })
            ->values();
    }
}

<?php

declare(strict_types=1);

namespace Spectra\Support\Alerts;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Spectra\Enums\AlertMetric;
use Spectra\Models\SpectraRequest;
use Spectra\Models\SpectraScore;
use Spectra\Support\Query\Percentiles;

/**
 * Measures an alert rule's metric over its window, from the stored calls or scores.
 */
class AlertEvaluator
{
    /**
     * Create a new alert evaluator instance.
     */
    public function __construct(
        private readonly Percentiles $percentiles,
    ) {}

    /**
     * Get the metric's value over the window ending now, or null when the
     * window has too few calls, or scores, for the metric to mean anything.
     */
    public function measure(AlertRule $rule, CarbonInterface $now): ?float
    {
        if ($rule->metric === AlertMetric::Score) {
            return $this->measureScore($rule, $now);
        }

        $calls = $this->buildWindowQuery($rule, $now);
        $count = $calls->clone()->count();

        if ($rule->metric->needsVolume() && $count < $rule->minRequests) {
            return null;
        }

        $successful = $calls->clone()->successful();

        return match ($rule->metric) {
            AlertMetric::ErrorRate => ($count - $successful->count()) / $count,
            AlertMetric::LatencyP95 => $this->measureLatencyP95($successful),
            AlertMetric::LatencyAverage => $this->castToFloat($successful->avg('latency_ms')),
            AlertMetric::Cost => (float) $successful->sum('total_cost_in_cents'),
            AlertMetric::Requests => (float) $count,
        };
    }

    /**
     * Measure the average of the rule's score, whoever gave it. A yes counts
     * as 1 and a no as 0; a category has no value, so it is left out.
     */
    private function measureScore(AlertRule $rule, CarbonInterface $now): ?float
    {
        $scores = SpectraScore::query()
            ->where('name', $rule->score)
            ->whereNotNull('value')
            ->where('created_at', '>', $now->copy()->subMinutes($rule->windowMinutes))
            ->where('created_at', '<=', $now);

        return $scores->clone()->count() < $rule->minRequests ? null : $this->castToFloat($scores->avg('value'));
    }

    /**
     * Get the rule's calls created in the window that ends now.
     *
     * @return Builder<SpectraRequest>
     */
    private function buildWindowQuery(AlertRule $rule, CarbonInterface $now): Builder
    {
        return SpectraRequest::query()
            ->where('created_at', '>', $now->copy()->subMinutes($rule->windowMinutes))
            ->where('created_at', '<=', $now)
            ->when($rule->provider !== null, fn (Builder $query) => $query->where('provider', $rule->provider))
            ->when($rule->model !== null, fn (Builder $query) => $query->where(fn (Builder $model) => $model
                ->where('model', $rule->model)
                ->orWhere('snapshot', $rule->model)));
    }

    /**
     * Measure the 95th percentile of the successful calls' latency.
     *
     * @param  Builder<SpectraRequest>  $successful
     */
    private function measureLatencyP95(Builder $successful): ?float
    {
        $p95 = $this->percentiles->of($successful, 'latency_ms', [95])['p95'];

        return $p95 !== null ? (float) $p95 : null;
    }

    /**
     * Cast a database aggregate to a float, or null when there was nothing to aggregate.
     */
    private function castToFloat(mixed $value): ?float
    {
        return is_numeric($value) ? (float) $value : null;
    }
}

<?php

declare(strict_types=1);

namespace Spectra\Concerns;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Spectra\Data\UsageStats;
use Spectra\Models\SpectraRequest;
use Spectra\Support\DateRange;
use Spectra\Support\Value;

/**
 * Usage numbers for one trackable model (a user, a team): requests, tokens,
 * cost and latency over a period, and the same broken down by provider or
 * model.
 *
 * Request counts include failed requests; cost and latency cover successful
 * requests only (a 2xx status and no recorded error, SpectraRequest::SUCCESSFUL_SQL),
 * like the dashboard. A date-only end ("2026-01-31") includes that whole day.
 *
 * @phpstan-require-extends Model
 */
trait HasAiUsageStats
{
    /**
     * Get this model's AI usage since the start of today.
     */
    public function aiUsageToday(): UsageStats
    {
        return $this->getAiUsageForPeriod(today(), now());
    }

    /**
     * Get this model's AI usage since the start of this week.
     */
    public function aiUsageThisWeek(): UsageStats
    {
        return $this->getAiUsageForPeriod(now()->startOfWeek(), now());
    }

    /**
     * Get this model's AI usage since the start of this month.
     */
    public function aiUsageThisMonth(): UsageStats
    {
        return $this->getAiUsageForPeriod(now()->startOfMonth(), now());
    }

    /**
     * Get this model's request counts, tokens, cost and latency between two dates.
     */
    public function getAiUsageForPeriod(CarbonInterface|string $start, CarbonInterface|string $end): UsageStats
    {
        $successful = SpectraRequest::SUCCESSFUL_SQL;

        $stats = $this->aiRequests()
            ->whereBetween('created_at', [$start, DateRange::inclusiveEnd($end)])
            ->selectRaw("
                COUNT(*) as request_count,
                SUM(CASE WHEN {$successful} THEN 1 ELSE 0 END) as successful_count,
                SUM(CASE WHEN {$successful} THEN 0 ELSE 1 END) as failed_count,
                SUM(prompt_tokens) as prompt_sum,
                SUM(completion_tokens) as completion_sum,
                SUM(prompt_tokens + completion_tokens) as tokens_sum,
                SUM(CASE WHEN {$successful} THEN total_cost_in_cents ELSE 0 END) as total_cost_in_cents,
                AVG(CASE WHEN {$successful} THEN latency_ms END) as avg_latency_ms,
                MIN(CASE WHEN {$successful} THEN latency_ms END) as min_latency_ms,
                MAX(CASE WHEN {$successful} THEN latency_ms END) as max_latency_ms
            ")
            ->first();

        $requestCount = Value::int($stats?->request_count);
        $successfulCount = Value::int($stats?->successful_count);
        $totalCostInCents = (float) $stats?->total_cost_in_cents;

        return new UsageStats(
            requestCount: $requestCount,
            successfulCount: $successfulCount,
            failedCount: Value::int($stats?->failed_count),
            successRate: $requestCount > 0
                ? round(($successfulCount / $requestCount) * 100, 2)
                : 0,
            promptTokens: Value::int($stats?->prompt_sum),
            completionTokens: Value::int($stats?->completion_sum),
            totalTokens: Value::int($stats?->tokens_sum),
            totalCostInCents: $totalCostInCents,
            totalCost: round($totalCostInCents / 100, 4),
            avgLatencyMs: round(Value::float($stats?->avg_latency_ms), 2),
            minLatencyMs: Value::int($stats?->min_latency_ms),
            maxLatencyMs: Value::int($stats?->max_latency_ms),
        );
    }

    /**
     * Get this model's requests, tokens and cost per provider, this month by default.
     *
     * @return array<string, array{request_count: int, total_tokens: int, total_cost_in_cents: float, total_cost: float}>
     */
    public function getAiUsageByProvider(CarbonInterface|string|null $start = null, CarbonInterface|string|null $end = null): array
    {
        $start ??= now()->startOfMonth();
        $end ??= now();

        $successful = SpectraRequest::SUCCESSFUL_SQL;

        return $this->aiRequests()
            ->whereBetween('created_at', [$start, DateRange::inclusiveEnd($end)])
            ->selectRaw("
                provider,
                COUNT(*) as request_count,
                SUM(prompt_tokens + completion_tokens) as tokens_sum,
                SUM(CASE WHEN {$successful} THEN total_cost_in_cents ELSE 0 END) as total_cost_in_cents
            ")
            ->groupBy('provider')
            ->get()
            ->mapWithKeys(fn ($item): array => [
                $item->provider => [
                    'request_count' => Value::int($item->request_count),
                    'total_tokens' => Value::int($item->tokens_sum),
                    'total_cost_in_cents' => $item->total_cost_in_cents,
                    'total_cost' => round($item->total_cost_in_cents / 100, 4),
                ],
            ])
            ->all();
    }

    /**
     * Get this model's requests, tokens and cost per provider and model, this month by default.
     *
     * @return array<int, array{provider: string, model: string, request_count: int, total_tokens: int, total_cost_in_cents: float, total_cost: float}>
     */
    public function getAiUsageByModel(CarbonInterface|string|null $start = null, CarbonInterface|string|null $end = null): array
    {
        $start ??= now()->startOfMonth();
        $end ??= now();

        $successful = SpectraRequest::SUCCESSFUL_SQL;

        return $this->aiRequests()
            ->whereBetween('created_at', [$start, DateRange::inclusiveEnd($end)])
            ->selectRaw("
                provider,
                model,
                COUNT(*) as request_count,
                SUM(prompt_tokens + completion_tokens) as tokens_sum,
                SUM(CASE WHEN {$successful} THEN total_cost_in_cents ELSE 0 END) as total_cost_in_cents
            ")
            ->groupBy('provider', 'model')
            ->get()
            ->map(fn ($item): array => [
                'provider' => $item->provider,
                'model' => $item->model,
                'request_count' => Value::int($item->request_count),
                'total_tokens' => Value::int($item->tokens_sum),
                'total_cost_in_cents' => $item->total_cost_in_cents,
                'total_cost' => round($item->total_cost_in_cents / 100, 4),
            ])
            ->all();
    }

    /**
     * Get this model's most recent AI requests.
     *
     * @return Collection<int, SpectraRequest>
     */
    public function recentAiRequests(int $limit = 10): Collection
    {
        return $this->aiRequests()
            ->latest('created_at')
            ->limit($limit)
            ->get();
    }

    /**
     * Get this model's AI requests that cost the most.
     *
     * @return Collection<int, SpectraRequest>
     */
    public function expensiveAiRequests(int $limit = 10): Collection
    {
        return $this->aiRequests()
            ->orderByDesc('total_cost_in_cents')
            ->limit($limit)
            ->get();
    }
}

<?php

declare(strict_types=1);

namespace Spectra\Support\Query;

use Carbon\CarbonInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Spectra\Data\UsageStats;
use Spectra\Models\SpectraRequest;
use Spectra\Support\Concerns\AggregatesSuccessfulRequests;
use Spectra\Support\DateRange;
use Spectra\Support\Value;

/**
 * The fluent usage query behind `Spectra::usage()`: filter by provider,
 * model, trackable, tag, outcome and period, then read counts, tokens, cost
 * and latency.
 *
 * Request counts and tokens include failed requests; cost and latency cover
 * successful requests only (a 2xx status and no recorded error), the same
 * convention as the dashboard, so a failed call never adds spend or skews
 * latency. Its method names and result keys are public API.
 */
class UsageQueryBuilder
{
    use AggregatesSuccessfulRequests;

    /** @var Builder<SpectraRequest> */
    protected Builder $query;

    protected ?CarbonInterface $startDate = null;

    protected ?CarbonInterface $endDate = null;

    /**
     * Create a new usage query over all tracked requests.
     */
    public function __construct()
    {
        $this->query = SpectraRequest::query();
    }

    /**
     * Give a cloned builder a query of its own.
     */
    public function __clone(): void
    {
        $this->query = $this->query->clone();
    }

    /**
     * Limit the query to requests to the given provider.
     */
    public function provider(string $provider): self
    {
        $this->query->where('provider', $provider);

        return $this;
    }

    /**
     * Limit the query to requests for the given model.
     */
    public function model(string $model): self
    {
        $this->query->where('model', $model);

        return $this;
    }

    /**
     * Limit the query to requests tracked for the given model (a user, team…).
     */
    public function forTrackable(Model $trackable): self
    {
        $this->query->where('trackable_type', $trackable->getMorphClass())
            ->where('trackable_id', Value::string($trackable->getKey()));

        return $this;
    }

    /**
     * Limit the query to requests made between the two dates, the end date inclusive.
     */
    public function between(CarbonInterface|string $start, CarbonInterface|string $end): self
    {
        $this->startDate = $start instanceof CarbonInterface ? $start : Date::parse($start);
        $this->endDate = DateRange::inclusiveEnd($end);

        $this->query->whereBetween('created_at', [$this->startDate, $this->endDate]);

        return $this;
    }

    /**
     * Limit the query to requests made since the start of today.
     */
    public function today(): self
    {
        return $this->between(today(), now());
    }

    /**
     * Limit the query to requests made since the start of this week.
     */
    public function thisWeek(): self
    {
        return $this->between(now()->startOfWeek(), now());
    }

    /**
     * Limit the query to requests made since the start of this month.
     */
    public function thisMonth(): self
    {
        return $this->between(now()->startOfMonth(), now());
    }

    /**
     * Limit the query to requests made in the last given number of days.
     */
    public function lastDays(int $days): self
    {
        return $this->between(now()->subDays($days), now());
    }

    /**
     * Filter for successful requests only: a 2xx status code and no recorded error.
     */
    public function successful(): self
    {
        $this->query->successful();

        return $this;
    }

    /**
     * Filter for failed requests only (a status outside 2xx, none at all, or
     * an error recorded on a 2xx answer), so successful() and failed()
     * together cover every request exactly once.
     */
    public function failed(): self
    {
        $this->query->failed();

        return $this;
    }

    /**
     * Limit the query to requests with the given tag, or with any value of a `key:value` tag.
     */
    public function withTag(string $key, ?string $value = null): self
    {
        if ($value === null) {
            $this->query->whereHas('tags', function (Builder $query) use ($key): void {
                $query->where('name', $key)
                    ->orWhere('name', 'like', "{$key}:%");
            });
        } else {
            $this->query->whereRelation('tags', 'name', "{$key}:{$value}");
        }

        return $this;
    }

    /**
     * Get the number of matching requests, failed ones included.
     */
    public function count(): int
    {
        return $this->query->count();
    }

    /**
     * Get the prompt and completion tokens of the matching requests.
     */
    public function totalTokens(): int
    {
        return (int) $this->query->sum(DB::raw('prompt_tokens + completion_tokens'));
    }

    /**
     * Get the prompt tokens of the matching requests.
     */
    public function promptTokens(): int
    {
        return (int) $this->query->sum('prompt_tokens');
    }

    /**
     * Get the completion tokens of the matching requests.
     */
    public function completionTokens(): int
    {
        return (int) $this->query->sum('completion_tokens');
    }

    /**
     * Get the average latency of the successful matching requests, in milliseconds.
     */
    public function averageLatency(): float
    {
        $result = $this->query->clone()->selectRaw($this->successfulLatencyAvg('avg_latency_ms'))->toBase()->first();

        return round(Value::float($result->avg_latency_ms ?? 0), 2);
    }

    /**
     * Get the cost of the successful matching requests, in cents.
     */
    public function totalCostCents(): float
    {
        $result = $this->query->clone()->selectRaw($this->successfulCostSum('total_cost'))->toBase()->first();

        return Value::float($result->total_cost ?? 0);
    }

    /**
     * Get the cost of the successful matching requests in whole currency units (cents / 100).
     */
    public function totalCostDollars(): float
    {
        return round($this->totalCostCents() / 100, 4);
    }

    /**
     * Get the counts, tokens, cost and latency of the matching requests in one query.
     */
    public function stats(): UsageStats
    {
        $successful = SpectraRequest::SUCCESSFUL_SQL;

        $result = $this->query->clone()
            ->selectRaw("
                COUNT(*) as request_count,
                {$this->successfulCountExpression()} as successful_count,
                {$this->failedCountExpression()} as failed_count,
                SUM(prompt_tokens) as prompt_tokens,
                SUM(completion_tokens) as completion_tokens,
                SUM(prompt_tokens + completion_tokens) as tokens_sum,
                {$this->successfulCostExpression()} as total_cost,
                {$this->successfulLatencyExpression()} as avg_latency_ms,
                MIN(CASE WHEN {$successful} THEN latency_ms END) as min_latency_ms,
                MAX(CASE WHEN {$successful} THEN latency_ms END) as max_latency_ms
            ")
            ->first();

        if ($result === null) {
            return new UsageStats(
                requestCount: 0,
                successfulCount: 0,
                failedCount: 0,
                successRate: 0,
                promptTokens: 0,
                completionTokens: 0,
                totalTokens: 0,
                totalCostInCents: 0,
                totalCost: 0.0,
                avgLatencyMs: 0.0,
                minLatencyMs: 0,
                maxLatencyMs: 0,
            );
        }

        /** @var object{request_count: mixed, successful_count: mixed, failed_count: mixed, prompt_tokens: mixed, completion_tokens: mixed, tokens_sum: mixed, total_cost: mixed, avg_latency_ms: mixed, min_latency_ms: mixed, max_latency_ms: mixed} $result */
        return new UsageStats(
            requestCount: Value::int($result->request_count),
            successfulCount: Value::int($result->successful_count),
            failedCount: Value::int($result->failed_count),
            successRate: Value::int($result->request_count) > 0
                ? round((Value::int($result->successful_count) / Value::int($result->request_count)) * 100, 2)
                : 0,
            promptTokens: Value::int($result->prompt_tokens),
            completionTokens: Value::int($result->completion_tokens),
            totalTokens: Value::int($result->tokens_sum),
            totalCostInCents: Value::float($result->total_cost),
            totalCost: round(Value::float($result->total_cost) / 100, 4),
            avgLatencyMs: round(Value::float($result->avg_latency_ms), 2),
            minLatencyMs: Value::int($result->min_latency_ms),
            maxLatencyMs: Value::int($result->max_latency_ms),
        );
    }

    /**
     * Get the request count, tokens, cost and latency per provider.
     *
     * @return Collection<int, array{provider: string, request_count: int, total_tokens: int, total_cost_in_cents: float, total_cost: float, avg_latency_ms: float}>
     */
    public function byProvider(): Collection
    {
        return $this->query->clone()
            ->selectRaw("
                provider,
                COUNT(*) as request_count,
                SUM(prompt_tokens + completion_tokens) as tokens_sum,
                {$this->successfulCostExpression()} as total_cost,
                {$this->successfulLatencyExpression()} as avg_latency_ms
            ")
            ->groupBy('provider')
            ->get()
            ->map(fn (SpectraRequest $item): array => [
                'provider' => $item->provider,
                'request_count' => Value::int($item->request_count),
                'total_tokens' => Value::int($item->tokens_sum),
                'total_cost_in_cents' => Value::float($item->total_cost),
                'total_cost' => round(Value::float($item->total_cost) / 100, 4),
                'avg_latency_ms' => round(Value::float($item->avg_latency_ms), 2),
            ]);
    }

    /**
     * Get the request count, tokens, cost and latency per provider and model.
     *
     * @return Collection<int, array{provider: string, model: string, request_count: int, total_tokens: int, total_cost_in_cents: float, total_cost: float, avg_latency_ms: float}>
     */
    public function byModel(): Collection
    {
        return $this->query->clone()
            ->selectRaw("
                provider,
                model,
                COUNT(*) as request_count,
                SUM(prompt_tokens + completion_tokens) as tokens_sum,
                {$this->successfulCostExpression()} as total_cost,
                {$this->successfulLatencyExpression()} as avg_latency_ms
            ")
            ->groupBy('provider', 'model')
            ->get()
            ->map(fn (SpectraRequest $item): array => [
                'provider' => $item->provider,
                'model' => $item->model,
                'request_count' => Value::int($item->request_count),
                'total_tokens' => Value::int($item->tokens_sum),
                'total_cost_in_cents' => Value::float($item->total_cost),
                'total_cost' => round(Value::float($item->total_cost) / 100, 4),
                'avg_latency_ms' => round(Value::float($item->avg_latency_ms), 2),
            ]);
    }

    /**
     * Get the request count, tokens and cost per day for the last given number of days.
     *
     * @return Collection<int, array{date: mixed, request_count: int, total_tokens: int, total_cost_in_cents: float, total_cost: float}>
     */
    public function dailyUsage(int $days = 30): Collection
    {
        return (clone $this)->lastDays($days)
            ->query
            ->selectRaw("
                DATE(created_at) as date,
                COUNT(*) as request_count,
                SUM(prompt_tokens + completion_tokens) as tokens_sum,
                {$this->successfulCostExpression()} as total_cost
            ")
            ->groupBy('date')
            ->orderBy('date')
            ->get()
            ->map(fn (SpectraRequest $item): array => [
                'date' => $item->date,
                'request_count' => Value::int($item->request_count),
                'total_tokens' => Value::int($item->tokens_sum),
                'total_cost_in_cents' => Value::float($item->total_cost),
                'total_cost' => round(Value::float($item->total_cost) / 100, 4),
            ]);
    }

    /**
     * Get the underlying Eloquent query, with every filter applied so far.
     *
     * @return Builder<SpectraRequest>
     */
    public function getQuery(): Builder
    {
        return $this->query;
    }

    /**
     * Get the matching requests.
     *
     * @return Collection<int, SpectraRequest>
     */
    public function get(): Collection
    {
        return $this->query->get();
    }

    /**
     * Get the matching requests a page at a time.
     *
     * @return LengthAwarePaginator<int, SpectraRequest>
     */
    public function paginate(int $perPage = 15): LengthAwarePaginator
    {
        return $this->query->paginate($perPage);
    }
}

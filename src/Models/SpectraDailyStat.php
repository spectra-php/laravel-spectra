<?php

declare(strict_types=1);

namespace Spectra\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Guarded;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Date;
use RuntimeException;
use Spectra\Support\Query\DailyStatUpsert;
use Spectra\Support\Query\RollupSchema;
use Spectra\Support\Value;

/**
 * One day's pre-aggregated usage for a provider, model and model type,
 * globally (no trackable) or for one trackable. StatsAggregator keeps these
 * rows in step with spectra_requests so long-range reports don't scan the
 * raw requests table.
 *
 * Counts include failed requests; total_cost_in_cents and the latency
 * columns cover successful requests only, the package-wide convention.
 *
 * @property string $id
 * @property CarbonInterface $date
 * @property string $provider
 * @property string $model
 * @property string|null $model_type
 * @property string|null $trackable_type
 * @property string|null $trackable_id
 * @property int $request_count
 * @property int $successful_count
 * @property int $failed_count
 * @property int $prompt_tokens
 * @property int $completion_tokens
 * @property int $total_tokens
 * @property int $total_images
 * @property int $total_videos
 * @property float $total_duration_seconds
 * @property int $total_input_characters
 * @property int $total_reasoning_tokens
 * @property int $total_cached_tokens
 * @property int $total_cache_write_tokens
 * @property int $total_pages
 * @property float $total_cost_in_cents
 * @property int $total_latency_ms
 * @property int|null $min_latency_ms
 * @property int|null $max_latency_ms
 * @property string|null $stat_key
 * @property int|null $latency_samples
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read float|null $avg_latency_ms
 * @property-read float $success_rate
 * @property-read float $total_cost_in_dollars
 * @property-read mixed $requests
 * @property-read mixed $successful
 * @property-read mixed $failed
 * @property-read mixed $tokens
 * @property-read mixed $cost
 * @property-read mixed $successful_requests
 * @property-read mixed $total_requests
 * @property-read mixed $failed_requests
 * @property-read mixed $total_prompt_tokens
 * @property-read mixed $total_completion_tokens
 */
#[Guarded(['id'])]
class SpectraDailyStat extends Model
{
    use HasUuids;

    /**
     * Get the attributes that should be cast.
     */
    protected function casts(): array
    {
        return [
            'date' => 'date',
            'request_count' => 'integer',
            'successful_count' => 'integer',
            'failed_count' => 'integer',
            'prompt_tokens' => 'integer',
            'completion_tokens' => 'integer',
            'total_tokens' => 'integer',
            'total_images' => 'integer',
            'total_videos' => 'integer',
            'total_duration_seconds' => 'float',
            'total_input_characters' => 'integer',
            'total_reasoning_tokens' => 'integer',
            'total_cached_tokens' => 'integer',
            'total_cache_write_tokens' => 'integer',
            'total_pages' => 'integer',
            'total_cost_in_cents' => 'float',
            'total_latency_ms' => 'integer',
            'min_latency_ms' => 'integer',
            'max_latency_ms' => 'integer',
            'latency_samples' => 'integer',
        ];
    }

    /**
     * Get the database connection Spectra's tables live on.
     */
    public function getConnectionName(): ?string
    {
        return Value::stringOrNull(config('spectra.storage.connection'));
    }

    /**
     * Get the model these stats belong to, or null for the global row.
     *
     * @return MorphTo<Model, $this>
     */
    public function trackable(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * Get the day's average latency per successful request, or null when none succeeded.
     *
     * @return Attribute<float|null, never>
     */
    protected function avgLatencyMs(): Attribute
    {
        return Attribute::get(fn (): ?float => $this->successful_count === 0
            ? null
            : round($this->total_latency_ms / $this->successful_count, 2));
    }

    /**
     * Get the percentage of the day's requests that succeeded.
     *
     * @return Attribute<float, never>
     */
    protected function successRate(): Attribute
    {
        return Attribute::get(fn (): float => $this->request_count === 0
            ? 0.0
            : round(($this->successful_count / $this->request_count) * 100, 2));
    }

    /**
     * Get the day's total cost in dollars, from the stored cents.
     *
     * @return Attribute<float, never>
     */
    protected function totalCostInDollars(): Attribute
    {
        return Attribute::get(fn (): float => $this->total_cost_in_cents / 100);
    }

    /**
     * Scope the query to the days between two dates, both included.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    #[Scope]
    protected function dateRange(Builder $query, CarbonInterface|string $start, CarbonInterface|string $end): Builder
    {
        // Compare calendar dates: SQLite stores the date cast as
        // "Y-m-d 00:00:00", so a "Y-m-d" end bound would drop the end day.
        return $query
            ->whereDate('date', '>=', Date::parse($start)->format('Y-m-d'))
            ->whereDate('date', '<=', Date::parse($end)->format('Y-m-d'));
    }

    /**
     * Scope the query to one provider's stats.
     *
     * Kept as a scopeX() method: a #[Scope] method named after a column
     * (`provider`) would be read as a relation when that column isn't loaded.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeProvider(Builder $query, string $provider): Builder
    {
        return $query->where('provider', $provider);
    }

    /**
     * Scope the query to one model's stats.
     *
     * Kept as a scopeX() method: a #[Scope] method named after a column
     * (`model`) would be read as a relation when that column isn't loaded.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeModel(Builder $query, string $model): Builder
    {
        return $query->where('model', $model);
    }

    /**
     * Scope the query to the stats of one trackable model.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    #[Scope]
    protected function forTrackable(Builder $query, Model $trackable): Builder
    {
        // Bound as a string, so MySQL can use the index on the string column.
        return $query->where('trackable_type', $trackable->getMorphClass())
            ->where('trackable_id', Value::string($trackable->getKey()));
    }

    /**
     * Scope the query to the rows not tied to a trackable.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    #[Scope]
    protected function global(Builder $query): Builder
    {
        return $query->whereNull('trackable_type');
    }

    /**
     * Scope the query to one model type's stats.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    #[Scope]
    protected function modelType(Builder $query, string $modelType): Builder
    {
        return $query->where('model_type', $modelType);
    }

    /**
     * Add one request to the day's stats. A failed request counts, but its
     * cost and latency are left out, as everywhere in Spectra.
     *
     * Kept for backwards compatibility; StatsAggregator calls accumulate() directly.
     */
    public static function record(
        string $date,
        string $provider,
        string $model,
        ?string $trackableType,
        string|int|null $trackableId,
        bool $successful,
        int $promptTokens,
        int $completionTokens,
        float $cost,
        ?int $latencyMs,
        ?string $modelType = null,
        int $imageCount = 0,
        int $videoCount = 0,
        float $durationSeconds = 0,
        int $inputCharacters = 0,
        int $reasoningTokens = 0,
        int $cachedTokens = 0,
        int $cacheWriteTokens = 0,
        int $pages = 0,
    ): void {
        static::accumulate(
            date: $date,
            provider: $provider,
            model: $model,
            modelType: $modelType,
            trackableType: $trackableType,
            trackableId: $trackableId,
            increments: [
                'request_count' => 1,
                'successful_count' => $successful ? 1 : 0,
                'failed_count' => $successful ? 0 : 1,
                'prompt_tokens' => $promptTokens,
                'completion_tokens' => $completionTokens,
                'total_tokens' => $promptTokens + $completionTokens,
                'total_cached_tokens' => $cachedTokens,
                'total_cache_write_tokens' => $cacheWriteTokens,
                'total_images' => $imageCount,
                'total_videos' => $videoCount,
                'total_pages' => $pages,
                'total_duration_seconds' => $durationSeconds,
                'total_input_characters' => $inputCharacters,
                'total_reasoning_tokens' => $reasoningTokens,
                'total_cost_in_cents' => $successful ? $cost : 0,
                'total_latency_ms' => $successful ? ($latencyMs ?? 0) : 0,
                'latency_samples' => $successful && $latencyMs !== null ? 1 : 0,
            ],
            latencyMs: $successful ? $latencyMs : null,
        );
    }

    /**
     * Add the given amounts to one day/provider/model/trackable row, creating
     * it first when needed.
     *
     * Amounts may be negative to move a request between the successful and
     * failed counts.
     *
     * @param  array<string, int|float>  $increments
     */
    public static function accumulate(
        string $date,
        string $provider,
        string $model,
        ?string $modelType,
        ?string $trackableType,
        string|int|null $trackableId,
        array $increments,
        ?int $latencyMs = null,
    ): void {
        // Rounded to the column's precision first: a retried or repeated write
        // has nothing to add, and float noise must not lock the row for that.
        $increments = Arr::where(
            Arr::map($increments, fn (int|float $value) => is_float($value) ? round($value, 6) : $value),
            fn (int|float $value) => $value != 0,
        );

        if ($increments === [] && $latencyMs === null) {
            return;
        }

        $trackableIdString = $trackableId !== null ? (string) $trackableId : null;
        $latencyMs = $latencyMs !== null ? max(0, $latencyMs) : null;

        $hasKey = app(RollupSchema::class)->hasStatKey();
        $upsert = app(DailyStatUpsert::class);

        if (! $hasKey) {
            unset($increments['latency_samples']);
        } elseif ($upsert->supports($increments)) {
            $upsert->run($date, $provider, $model, $modelType, $trackableType, $trackableIdString, $increments, $latencyMs);

            return;
        }

        if ($increments === [] && $latencyMs === null) {
            return;
        }

        $find = fn () => static::query()
            ->whereDate('date', $date)
            ->where('provider', $provider)
            ->where('model', $model)
            ->when(
                $modelType === null,
                fn ($query) => $query->whereNull('model_type'),
                fn ($query) => $query->where('model_type', $modelType)
            )
            ->when(
                $trackableType === null,
                fn ($query) => $query->whereNull('trackable_type')->whereNull('trackable_id'),
                fn ($query) => $query->where('trackable_type', $trackableType)->where('trackable_id', $trackableIdString)
            )
            ->first();

        $stat = $find();

        if ($stat === null) {
            try {
                $stat = static::query()->forceCreate([
                    'date' => $date,
                    'provider' => $provider,
                    'model' => $model,
                    'model_type' => $modelType,
                    'trackable_type' => $trackableType,
                    'trackable_id' => $trackableIdString,
                    ...($hasKey ? ['stat_key' => DailyStatUpsert::key($date, $provider, $model, $modelType, $trackableType, $trackableIdString)] : []),
                ]);
            } catch (UniqueConstraintViolationException) {
                // Another worker created the row between our read and insert.
                $stat = $find() ?? throw new RuntimeException('Spectra daily stat row disappeared during insert.');
            }
        }

        $key = $stat->getKey();

        if ($increments !== []) {
            static::query()->whereKey($key)->incrementEach($increments);
        }

        if ($latencyMs !== null) {
            static::query()
                ->whereKey($key)
                ->where(fn (Builder $latencyQuery) => $latencyQuery->whereNull('min_latency_ms')->orWhere('min_latency_ms', '>', $latencyMs))
                ->update(['min_latency_ms' => $latencyMs]);

            static::query()
                ->whereKey($key)
                ->where(fn (Builder $latencyQuery) => $latencyQuery->whereNull('max_latency_ms')->orWhere('max_latency_ms', '<', $latencyMs))
                ->update(['max_latency_ms' => $latencyMs]);
        }
    }

    /**
     * Get the summed usage, cost and latency over a date range, optionally filtered.
     *
     * @return array<string, mixed>
     */
    public static function getAggregatedStats(
        CarbonInterface|string $start,
        CarbonInterface|string $end,
        ?string $provider = null,
        ?string $model = null,
        ?Model $trackable = null,
        ?string $modelType = null
    ): array {
        $query = static::query()->dateRange($start, $end);

        if ($provider) {
            $query->provider($provider);
        }

        if ($model) {
            $query->model($model);
        }

        // A tracked call has a row of its own and is in the global row: read one or the other.
        $trackable ? $query->forTrackable($trackable) : $query->global();

        if ($modelType !== null) {
            $query->modelType($modelType);
        }

        /** @var static $stats */
        $stats = $query->selectRaw('
            SUM(request_count) as total_requests,
            SUM(successful_count) as successful_requests,
            SUM(failed_count) as failed_requests,
            SUM(prompt_tokens) as total_prompt_tokens,
            SUM(completion_tokens) as total_completion_tokens,
            SUM(total_tokens) as total_tokens,
            SUM(total_images) as total_images,
            SUM(total_videos) as total_videos,
            SUM(total_duration_seconds) as total_duration_seconds,
            SUM(total_input_characters) as total_input_characters,
            SUM(total_reasoning_tokens) as total_reasoning_tokens,
            SUM(total_cached_tokens) as total_cached_tokens,
            SUM(total_cache_write_tokens) as total_cache_write_tokens,
            SUM(total_pages) as total_pages,
            SUM(total_cost_in_cents) as total_cost_in_cents,
            SUM(total_latency_ms) as total_latency_ms,
            MIN(min_latency_ms) as min_latency_ms,
            MAX(max_latency_ms) as max_latency_ms
        ')->first();

        $totalRequests = Value::int($stats->total_requests ?? 0);
        $successfulRequests = Value::int($stats->successful_requests ?? 0);
        $totalLatencyMs = $stats->total_latency_ms ?? 0;

        return [
            'total_requests' => $totalRequests,
            'successful_requests' => $successfulRequests,
            'failed_requests' => Value::int($stats->failed_requests ?? 0),
            'success_rate' => $totalRequests > 0
                ? round(($successfulRequests / $totalRequests) * 100, 2)
                : 0,
            'total_prompt_tokens' => Value::int($stats->total_prompt_tokens ?? 0),
            'total_completion_tokens' => Value::int($stats->total_completion_tokens ?? 0),
            'total_tokens' => $stats->total_tokens ?? 0,
            'total_images' => $stats->total_images ?? 0,
            'total_videos' => $stats->total_videos ?? 0,
            'total_duration_seconds' => (float) ($stats->total_duration_seconds ?? 0),
            'total_input_characters' => $stats->total_input_characters ?? 0,
            'total_reasoning_tokens' => $stats->total_reasoning_tokens ?? 0,
            'total_cached_tokens' => $stats->total_cached_tokens ?? 0,
            'total_cache_write_tokens' => $stats->total_cache_write_tokens ?? 0,
            'total_pages' => $stats->total_pages ?? 0,
            'total_cost_in_cents' => (float) ($stats->total_cost_in_cents ?? 0),
            'total_cost' => (float) ($stats->total_cost_in_cents ?? 0) / 100,
            'avg_latency_ms' => $successfulRequests > 0
                ? round($totalLatencyMs / $successfulRequests, 2)
                : null,
            'min_latency_ms' => $stats->min_latency_ms,
            'max_latency_ms' => $stats->max_latency_ms,
        ];
    }

    /**
     * Get the requests, tokens and cost for each day in a date range.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function getDailyBreakdown(
        CarbonInterface|string $start,
        CarbonInterface|string $end,
        ?string $provider = null,
        ?Model $trackable = null
    ): array {
        $query = static::query()
            ->dateRange($start, $end)
            ->select('date')
            ->selectRaw('SUM(request_count) as requests')
            ->selectRaw('SUM(successful_count) as successful')
            ->selectRaw('SUM(failed_count) as failed')
            ->selectRaw('SUM(total_tokens) as tokens')
            ->selectRaw('SUM(total_cost_in_cents) as cost')
            ->groupBy('date')
            ->orderBy('date');

        if ($provider) {
            $query->provider($provider);
        }

        // A tracked call has a row of its own and is in the global row: read one or the other.
        $trackable ? $query->forTrackable($trackable) : $query->global();

        return $query->get()->map(fn (self $row) => [
            'date' => $row->date->format('Y-m-d'),
            'requests' => Value::int($row->requests),
            'successful' => Value::int($row->successful),
            'failed' => Value::int($row->failed),
            'tokens' => Value::int($row->tokens),
            'cost_cents' => Value::float($row->cost),
            'cost' => Value::float($row->cost) / 100,
        ])->all();
    }

    /**
     * Get the requests, tokens and cost per provider in a date range.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function getStatsByProvider(
        CarbonInterface|string $start,
        CarbonInterface|string $end,
        ?Model $trackable = null
    ): array {
        $query = static::query()
            ->dateRange($start, $end)
            ->select('provider')
            ->selectRaw('SUM(request_count) as requests')
            ->selectRaw('SUM(total_tokens) as tokens')
            ->selectRaw('SUM(total_cost_in_cents) as cost')
            ->groupBy('provider')
            ->orderByDesc('requests');

        // A tracked call has a row of its own and is in the global row: read one or the other.
        $trackable ? $query->forTrackable($trackable) : $query->global();

        return $query->get()->map(fn (self $row) => [
            'provider' => $row->provider,
            'requests' => Value::int($row->requests),
            'tokens' => Value::int($row->tokens),
            'cost_cents' => Value::float($row->cost),
            'cost' => Value::float($row->cost) / 100,
        ])->all();
    }

    /**
     * Get the requests, tokens and cost per provider and model in a date range.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function getStatsByModel(
        CarbonInterface|string $start,
        CarbonInterface|string $end,
        ?string $provider = null,
        ?Model $trackable = null
    ): array {
        $query = static::query()
            ->dateRange($start, $end)
            ->select('provider', 'model')
            ->selectRaw('SUM(request_count) as requests')
            ->selectRaw('SUM(total_tokens) as tokens')
            ->selectRaw('SUM(total_cost_in_cents) as cost')
            ->groupBy('provider', 'model')
            ->orderByDesc('requests');

        if ($provider) {
            $query->provider($provider);
        }

        // A tracked call has a row of its own and is in the global row: read one or the other.
        $trackable ? $query->forTrackable($trackable) : $query->global();

        return $query->get()->map(fn (self $row) => [
            'provider' => $row->provider,
            'model' => $row->model,
            'requests' => Value::int($row->requests),
            'tokens' => Value::int($row->tokens),
            'cost_cents' => Value::float($row->cost),
            'cost' => Value::float($row->cost) / 100,
        ])->all();
    }
}

<?php

declare(strict_types=1);

namespace Spectra\Actions\Dashboards\Sections;

use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Spectra\Data\Responses\DashboardTraceResponse;
use Spectra\Enums\SpanKind;
use Spectra\Models\SpectraRequest;
use Spectra\Models\SpectraSpan;
use Spectra\Support\Dashboards\DashboardScope;
use Spectra\Support\Query\DurationSql;
use Spectra\Support\Value;
use stdClass;

/**
 * One of the trackable's traces for a shared dashboard. Its columns are a fixed
 * list, so origins, endpoints, tool arguments and results are never read, and the
 * names of the app's routes and jobs are replaced.
 */
class GetDashboardTrace
{
    /** Calls and spans listed; a trace rarely has more. */
    private const int LIMIT = 500;

    /** ISO 8601 with milliseconds: calls of one trace are often under a second apart. */
    private const string ISO_MILLISECONDS = 'Y-m-d\\TH:i:s.vP';

    /**
     * Get the trace, or null unless every call in it is the trackable's.
     */
    public function __invoke(DashboardScope $scope, string $traceId, bool $showCosts, bool $showMessages): ?DashboardTraceResponse
    {
        if (! $scope->owns('trace_id', $traceId)) {
            return null;
        }

        $ownCalls = $scope->calls()->where('trace_id', $traceId);

        // Over every call, not only the ones listed below.
        /** @var stdClass $totals */
        $totals = $ownCalls->clone()->toBase()
            ->selectRaw('COUNT(*) as requests')
            ->selectRaw(DashboardScope::FAILED_SQL.' as failed')
            ->selectRaw(DashboardScope::COST_SQL.' as cost')
            ->selectRaw(DashboardScope::TOKENS_SQL.' as tokens')
            ->selectRaw(DurationSql::ofCalls($ownCalls->getModel()->getConnection()->getDriverName()).' as duration_ms')
            ->first();

        $calls = $scope->calls()
            ->where('trace_id', $traceId)
            ->select([
                'id', 'provider', 'model', 'model_type', 'span_id', 'parent_span_id', 'status_code', 'error_type',
                'is_streaming', 'prompt_tokens', 'completion_tokens', 'total_cost_in_cents', 'latency_ms',
                'created_at', 'started_at',
            ])
            ->orderByRaw('COALESCE(started_at, created_at)')
            ->orderBy('id')
            ->limit(self::LIMIT)
            ->get();

        $spans = $this->spans($traceId);

        $earliest = collect([$calls->map(fn (SpectraRequest $call): ?CarbonInterface => $this->startOf($call))->min(), $spans->min('started_at')])->filter()->min();
        $start = $earliest instanceof CarbonInterface ? $earliest : null;

        $requests = $calls->map(fn (SpectraRequest $call): array => [
            'id' => $call->id,
            'provider' => $call->provider,
            'provider_display_name' => $call->provider_display_name,
            'model' => $call->model,
            'model_type' => $call->model_type,
            'endpoint' => null,
            'origin' => null,
            'span_id' => $call->span_id,
            'parent_span_id' => $call->parent_span_id,
            'status_code' => $call->status_code,
            'is_error' => $call->isFailed(),
            'is_streaming' => $call->is_streaming,
            'total_tokens' => $call->prompt_tokens + $call->completion_tokens,
            'total_cost_in_cents' => $showCosts ? $call->total_cost_in_cents : null,
            'latency_ms' => $call->latency_ms,
            'created_at' => $call->created_at?->toIso8601String(),
            'started_at' => $this->startOf($call)?->format(self::ISO_MILLISECONDS),
            'offset_ms' => $this->offset($start, $this->startOf($call)),
            'is_current' => false,
        ])->values()->all();

        $spanRows = $spans->map(fn (SpectraSpan $span): array => [
            'span_id' => $span->span_id,
            'parent_span_id' => $span->parent_span_id,
            'name' => match ($span->kind) {
                SpanKind::Request => 'Request',
                SpanKind::Job => 'Background job',
                SpanKind::Command => 'Command',
                default => $span->name,
            },
            'kind' => $span->kind->value,
            'origin' => null,
            'is_error' => $span->isFailed(),
            'error_message' => $showMessages ? $span->error_message : null,
            'attributes' => (object) [],
            'started_at' => $span->started_at->format(self::ISO_MILLISECONDS),
            'offset_ms' => $this->offset($start, $span->started_at),
            'duration_ms' => $span->duration_ms,
        ])->values()->all();

        $ends = [0, ...array_map(fn (array $call): int => ($call['offset_ms'] ?? 0) + ($call['latency_ms'] ?? 0), $requests), ...array_map(fn (array $span): int => ($span['offset_ms'] ?? 0) + $span['duration_ms'], $spanRows)];

        return new DashboardTraceResponse(
            trace_id: $traceId,
            request_count: Value::int($totals->requests),
            failed_count: Value::int($totals->failed),
            total_cost_in_cents: $showCosts ? Value::float($totals->cost) : null,
            total_tokens: Value::int($totals->tokens),
            started_at: $start?->format(self::ISO_MILLISECONDS),
            duration_ms: (int) round(Value::float($totals->duration_ms)),
            timeline_ms: max($ends),
            truncated: Value::int($totals->requests) > $calls->count(),
            requests: $requests,
            spans: $spanRows,
        );
    }

    /**
     * Get the trace's spans, without their attributes; empty until the spans migration runs.
     *
     * @return Collection<int, SpectraSpan>
     */
    private function spans(string $traceId): Collection
    {
        return rescue(
            fn () => SpectraSpan::query()
                ->where('trace_id', $traceId)
                ->select(['span_id', 'parent_span_id', 'name', 'kind', 'status', 'error_message', 'started_at', 'ended_at', 'duration_ms'])
                ->oldest('started_at')
                ->limit(self::LIMIT)
                ->get()
                ->toBase(),
            fn (): Collection => new Collection,
            report: false,
        );
    }

    /**
     * Get when the call started, falling back to when it was recorded.
     */
    private function startOf(SpectraRequest $call): ?CarbonInterface
    {
        return $call->started_at ?? $call->created_at;
    }

    /**
     * Get the milliseconds from the start of the trace to the given time.
     */
    private function offset(?CarbonInterface $from, ?CarbonInterface $to): ?int
    {
        return ! $from instanceof CarbonInterface || ! $to instanceof CarbonInterface ? null : max(0, (int) round($from->diffInMilliseconds($to)));
    }
}

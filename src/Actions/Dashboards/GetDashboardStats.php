<?php

declare(strict_types=1);

namespace Spectra\Actions\Dashboards;

use Spectra\Data\DashboardStats;
use Spectra\Enums\ModelType;
use Spectra\Support\Dashboards\DashboardScope;
use Spectra\Support\DateRange;
use Spectra\Support\Value;
use stdClass;

/**
 * The headline numbers on a shared dashboard: counts and usage over every call,
 * cost and latency over successful ones. Costs are left out on a dashboard that
 * hides them.
 */
class GetDashboardStats
{
    /**
     * Get the trackable's totals, daily trend and per-type figures in the date range.
     */
    public function __invoke(DashboardScope $scope, DateRange $dateRange, bool $showCosts): DashboardStats
    {
        /** @var stdClass $totals */
        $totals = $scope->calls($dateRange)->toBase()
            ->selectRaw('COUNT(*) as requests')
            ->selectRaw(DashboardScope::TOKENS_SQL.' as tokens')
            ->selectRaw('COALESCE(SUM(image_count), 0) as images')
            ->selectRaw('COALESCE(SUM(video_count), 0) as videos')
            ->selectRaw("COALESCE(SUM(CASE WHEN model_type = 'tts' THEN input_characters ELSE 0 END), 0) as tts_characters")
            ->selectRaw("COALESCE(SUM(CASE WHEN model_type = 'stt' THEN duration_seconds ELSE 0 END), 0) as stt_seconds")
            ->selectRaw(DashboardScope::COST_SQL.' as cost')
            ->selectRaw(DashboardScope::LATENCY_SQL.' as latency')
            ->first();

        $trend = $scope->calls($dateRange)->toBase()
            ->selectRaw('DATE(created_at) as day, COUNT(*) as requests')
            ->groupBy('day')
            ->orderBy('day')
            ->get()
            ->map(fn (stdClass $row): int => Value::int($row->requests))
            ->all();

        $byType = $scope->calls($dateRange)->toBase()
            ->select('model_type')
            ->selectRaw('COUNT(*) as requests')
            ->selectRaw(DashboardScope::COST_SQL.' as cost')
            ->selectRaw(DashboardScope::LATENCY_SQL.' as latency')
            ->groupBy('model_type')
            ->get();

        return new DashboardStats(
            total_requests: Value::int($totals->requests),
            total_tokens: Value::int($totals->tokens),
            total_images: Value::int($totals->images),
            total_videos: Value::int($totals->videos),
            total_tts_characters: Value::int($totals->tts_characters),
            stt_duration_seconds: Value::float($totals->stt_seconds),
            avg_latency: Value::float($totals->latency ?? 0),
            total_cost: $showCosts ? Value::float($totals->cost) : null,
            request_trend: $trend,
            latency_by_model_type: $byType->map(fn (stdClass $row): array => [
                'model_type' => Value::string($row->model_type ?? 'unknown'),
                'label' => ModelType::labelFor(Value::stringOrNull($row->model_type)),
                'count' => Value::int($row->requests),
                'avg_latency' => Value::float($row->latency ?? 0),
            ])->values()->all(),
            cost_by_model_type: $showCosts
                ? $byType->mapWithKeys(fn (stdClass $row): array => [Value::string($row->model_type ?? 'unknown') => Value::float($row->cost)])->all()
                : null,
        );
    }
}

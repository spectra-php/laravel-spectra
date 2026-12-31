<?php

declare(strict_types=1);

namespace Spectra\Actions\Trackables;

use Spectra\Data\TrackableStats as TrackableStatsDto;
use Spectra\Support\DateRange;
use Spectra\Support\Query\RequestAggregateQuery;
use Spectra\Support\Value;

/**
 * The headline numbers on a trackable's detail screen: counts and usage over
 * every request, cost and latency over successful ones.
 */
class GetTrackableStats
{
    /**
     * Get the trackable's request, usage, cost and latency totals for the date range.
     */
    public function __invoke(string $type, string $id, DateRange $dateRange): TrackableStatsDto
    {
        $stats = RequestAggregateQuery::fromRollups($dateRange)
            ->forTrackable($type, $id)
            ->countAs('total_requests')
            ->tokenSum()
            ->usageSums()
            ->audioSums()
            ->successfulCost()
            ->successfulLatency('latency_avg')
            ->first();

        return new TrackableStatsDto(
            total_requests: Value::int($stats->total_requests ?? 0),
            total_tokens: Value::int($stats->tokens_sum ?? 0),
            total_images: Value::int($stats->images_sum ?? 0),
            total_videos: Value::int($stats->videos_sum ?? 0),
            total_tts_characters: Value::int($stats->tts_characters_sum ?? 0),
            tts_duration_seconds: Value::float($stats->tts_duration_sum ?? 0),
            stt_duration_seconds: Value::float($stats->stt_duration_sum ?? 0),
            total_cost: Value::float($stats->cost ?? 0),
            avg_latency: Value::float($stats->latency_avg ?? 0),
        );
    }
}

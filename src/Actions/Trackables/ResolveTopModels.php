<?php

declare(strict_types=1);

namespace Spectra\Actions\Trackables;

use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Collection;
use Spectra\Models\SpectraRequest;
use Spectra\Support\DateRange;
use Spectra\Support\Query\RequestAggregateQuery;

/**
 * The most used model of each trackable on one page of results, in one query
 * for the whole page.
 */
class ResolveTopModels
{
    /**
     * Get the most used model of each trackable on the page in the date range, keyed by type and id.
     *
     * @param  Collection<int, SpectraRequest>  $pageItems
     * @return array<string, string>
     */
    public function __invoke(Collection $pageItems, ?DateRange $dateRange = null): array
    {
        if ($pageItems->isEmpty()) {
            return [];
        }

        $pairs = $pageItems
            ->map(fn ($item): array => [
                'trackable_type' => $item->trackable_type,
                'trackable_id' => (string) $item->trackable_id,
            ])
            ->unique(fn ($pair): string => "{$pair['trackable_type']}:{$pair['trackable_id']}")
            ->values();

        $modelCounts = RequestAggregateQuery::fromRollups($dateRange)
            ->withTrackable()
            ->groupByColumns('trackable_type', 'trackable_id', 'model')
            ->countAs('model_count')
            ->orderByDesc('model_count')
            ->toQuery()
            ->where(function (Builder $query) use ($pairs): void {
                foreach ($pairs as $pair) {
                    $query->orWhere(function (Builder $inner) use ($pair): void {
                        $inner->where('trackable_type', $pair['trackable_type'])
                            ->where('trackable_id', $pair['trackable_id']);
                    });
                }
            })
            ->get();

        $topModels = [];
        foreach ($modelCounts as $row) {
            $key = "{$row->trackable_type}:{$row->trackable_id}";
            $topModels[$key] ??= $row->model;
        }

        return $topModels;
    }
}

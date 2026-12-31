<?php

declare(strict_types=1);

namespace Spectra\Actions\Dashboards;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Spectra\Data\ScoreSummary;
use Spectra\Enums\ScoreType;
use Spectra\Models\SpectraScore;
use Spectra\Support\Dashboards\DashboardScope;
use Spectra\Support\DateRange;
use Spectra\Support\Value;
use stdClass;

/**
 * The scores on the trackable's calls, traces and conversations on a shared
 * dashboard, by name; a trace or conversation shared with anyone else's calls
 * is left out. A score's comment and author are never read. Empty until
 * the scores migration runs.
 */
class GetDashboardScores
{
    /** Labels listed per categorical score. */
    private const int TOP_LABELS = 3;

    /** Score names listed. */
    private const int LIMIT = 20;

    /**
     * Get one row per score name and type, most given first.
     *
     * @return Collection<int, ScoreSummary>
     */
    public function __invoke(DashboardScope $scope, DateRange $dateRange): Collection
    {
        return rescue(fn (): Collection => $this->summarize($scope, $dateRange), new Collection, report: false);
    }

    /**
     * Aggregate the period's scores by name and type, with the top labels of categorical ones.
     *
     * @return Collection<int, ScoreSummary>
     */
    private function summarize(DashboardScope $scope, DateRange $dateRange): Collection
    {
        // A score on a trace or conversation that also holds someone else's call is about them too.
        $traces = $scope->withoutShared($scope->calls()->whereNotNull('trace_id'), 'trace_id')->select('trace_id');
        $conversations = $scope->withoutShared($scope->calls()->whereNotNull('conversation_id'), 'conversation_id')->select('conversation_id');

        $query = SpectraScore::query()->where(fn (Builder $scores) => $scores
            ->whereIn('request_id', $scope->calls()->select('id'))
            ->orWhereIn('trace_id', $traces)
            ->orWhereIn('conversation_id', $conversations));

        $dateRange->apply($query);

        $labels = $query->clone()->toBase()
            ->where('type', ScoreType::Categorical->value)
            ->select('name', 'label')
            ->selectRaw('COUNT(*) as label_count')
            ->groupBy('name', 'label')
            ->orderByDesc('label_count')
            ->get()
            ->groupBy('name');

        return $query->clone()->toBase()
            ->select('name', 'type')
            ->selectRaw('COUNT(*) as score_count, AVG(value) as average, MIN(value) as minimum, MAX(value) as maximum')
            ->groupBy('name', 'type')
            ->orderByDesc('score_count')
            ->limit(self::LIMIT)
            ->get()
            ->map(fn (stdClass $row): ScoreSummary => new ScoreSummary(
                name: Value::string($row->name),
                type: Value::string($row->type),
                count: Value::int($row->score_count),
                average: $row->average !== null ? round(Value::float($row->average), 4) : null,
                minimum: $row->minimum !== null ? Value::float($row->minimum) : null,
                maximum: $row->maximum !== null ? Value::float($row->maximum) : null,
                labels: $row->type === ScoreType::Categorical->value
                    ? $labels->get(Value::string($row->name), new Collection)
                        ->take(self::TOP_LABELS)
                        ->map(fn (stdClass $label): array => ['label' => Value::string($label->label), 'count' => Value::int($label->label_count)])
                        ->values()
                        ->all()
                    : [],
            ))
            ->values();
    }
}

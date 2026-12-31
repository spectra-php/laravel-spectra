<?php

declare(strict_types=1);

namespace Spectra\Actions\Dashboards;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Date;
use Spectra\Data\CostByDate;
use Spectra\Data\DashboardBreakdown;
use Spectra\Data\DashboardModelTypeRow;
use Spectra\Data\DashboardUsageRow;
use Spectra\Data\DashboardWidgetData;
use Spectra\Data\DataTransferObject;
use Spectra\Data\RequestByDate;
use Spectra\Data\Responses\DashboardResponse;
use Spectra\Enums\DashboardWidget;
use Spectra\Enums\ModelType;
use Spectra\Models\SpectraDashboard;
use Spectra\Support\Dashboards\DashboardScope;
use Spectra\Support\DateRange;
use Spectra\Support\ProviderRegistry;
use Spectra\Support\Value;
use stdClass;

/**
 * Everything a shared dashboard shows, from its own queries. The scope is the trackable model the
 * caller resolved, never a type or id from the request, and only the dashboard's
 * own widgets are queried. Costs are left out here, on the server, so a dashboard
 * that hides them never sends them.
 */
class BuildDashboard
{
    /**
     * Create a new build shared dashboard action instance.
     */
    public function __construct(
        private readonly GetDashboardStats $getStats,
        private readonly GetDashboardRecentRequests $getRecentRequests,
        private readonly GetDashboardBudgetLimits $getBudgetLimits,
        private readonly GetDashboardPerformance $getPerformance,
        private readonly GetDashboardScores $getScores,
        private readonly ProviderRegistry $providers,
    ) {}

    /**
     * Get the dashboard's widgets with their data for the trackable and period.
     */
    public function __invoke(SpectraDashboard $dashboard, Model $trackable, string $period): DashboardResponse
    {
        $dateRange = DateRange::forPeriod($period);
        $widgets = [];

        foreach ($dashboard->widgets as $entry) {
            $widget = DashboardWidget::tryFrom($entry['type']);

            if ($widget === null || ($widget->requiresCosts() && ! $dashboard->showsCosts())) {
                continue;
            }

            $widgets[] = new DashboardWidgetData(
                type: $widget->value,
                // The headline cards are a row of their own, as on the Overview.
                size: $widget === DashboardWidget::Stats ? 'full' : $entry['size'],
                data: $this->widgetData($widget, $trackable, $dateRange, $dashboard->showsCosts()),
            );
        }

        return new DashboardResponse(
            name: $dashboard->name,
            trackable_name: isset($trackable->name) && is_string($trackable->name) ? $trackable->name : null,
            period: $period,
            show_costs: $dashboard->showsCosts(),
            widgets: collect($widgets),
        );
    }

    /**
     * Get one widget's data.
     *
     * @return DataTransferObject|Collection<int, covariant mixed>
     */
    private function widgetData(DashboardWidget $widget, Model $trackable, DateRange $dateRange, bool $showCosts): DataTransferObject|Collection
    {
        $scope = new DashboardScope($trackable);

        return match ($widget) {
            DashboardWidget::Stats => ($this->getStats)($scope, $dateRange, $showCosts),
            DashboardWidget::CostTrend => $this->perDay($scope, $dateRange, DashboardScope::COST_SQL)
                ->map(fn (stdClass $row): CostByDate => new CostByDate(date: Date::parse(Value::string($row->day))->toDateString(), cost: Value::float($row->value))),
            DashboardWidget::RequestsTrend => $this->perDay($scope, $dateRange, 'COUNT(*)')
                ->map(fn (stdClass $row): RequestByDate => new RequestByDate(date: Date::parse(Value::string($row->day))->toDateString(), count: Value::int($row->value))),
            DashboardWidget::UsageByModel => $this->usage($scope, $dateRange, ['provider', 'model'], $showCosts, limit: 5),
            DashboardWidget::UsageByProvider => new DashboardBreakdown(
                providers: $this->usage($scope, $dateRange, ['provider'], showCosts: false),
                model_types: $this->modelTypes($scope, $dateRange),
            ),
            DashboardWidget::RecentRequests => ($this->getRecentRequests)($scope->type, $scope->id, $dateRange),
            DashboardWidget::Budget => ($this->getBudgetLimits)($trackable, $showCosts),
            DashboardWidget::Performance => ($this->getPerformance)($scope, $dateRange),
            DashboardWidget::Scores => ($this->getScores)($scope, $dateRange),
        };
    }

    /**
     * Get a value per day, oldest first.
     *
     * @param  literal-string  $valueSql
     * @return Collection<int, stdClass>
     */
    private function perDay(DashboardScope $scope, DateRange $dateRange, string $valueSql): Collection
    {
        return $scope->calls($dateRange)->toBase()
            ->selectRaw("DATE(created_at) as day, {$valueSql} as value")
            ->groupBy('day')
            ->orderBy('day')
            ->get();
    }

    /**
     * Get requests, tokens and spend per group of the given columns, most used first.
     *
     * @param  list<'provider'|'model'>  $columns
     * @return Collection<int, DashboardUsageRow>
     */
    private function usage(DashboardScope $scope, DateRange $dateRange, array $columns, bool $showCosts, ?int $limit = null): Collection
    {
        return $scope->calls($dateRange)->toBase()
            ->select($columns)
            ->selectRaw('COUNT(*) as requests')
            ->selectRaw(DashboardScope::TOKENS_SQL.' as tokens')
            ->selectRaw(DashboardScope::COST_SQL.' as cost')
            ->groupBy($columns)
            ->orderByDesc('requests')
            ->when($limit !== null, fn (Builder $query) => $query->limit((int) $limit))
            ->get()
            ->map(fn (stdClass $row): DashboardUsageRow => new DashboardUsageRow(
                provider: Value::stringOrNull($row->provider),
                provider_name: $this->providerName(Value::stringOrNull($row->provider)),
                model: Value::stringOrNull($row->model ?? null),
                requests: Value::int($row->requests),
                tokens: Value::int($row->tokens),
                cost: $showCosts ? Value::float($row->cost) : null,
            ))
            ->values();
    }

    /**
     * Get the requests per model type, without their cost.
     *
     * @return Collection<int, DashboardModelTypeRow>
     */
    private function modelTypes(DashboardScope $scope, DateRange $dateRange): Collection
    {
        return $scope->calls($dateRange)->toBase()
            ->select('model_type')
            ->selectRaw('COUNT(*) as requests')
            ->groupBy('model_type')
            ->get()
            ->map(fn (stdClass $row): DashboardModelTypeRow => new DashboardModelTypeRow(
                model_type: Value::string($row->model_type ?? 'unknown'),
                label: ModelType::labelFor(Value::stringOrNull($row->model_type)),
                count: Value::int($row->requests),
            ))
            ->values();
    }

    /**
     * Get a provider's display name, which a viewer can't look up themselves.
     */
    private function providerName(?string $provider): ?string
    {
        return $provider === null ? null : $this->providers->displayName($provider);
    }
}

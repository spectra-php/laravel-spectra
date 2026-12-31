<?php

declare(strict_types=1);

namespace Spectra\Actions\Dashboards\Sections;

use Illuminate\Support\Facades\Date;
use Spectra\Data\Responses\DashboardCostsResponse;
use Spectra\Enums\ModelType;
use Spectra\Support\Dashboards\DashboardScope;
use Spectra\Support\DateRange;
use Spectra\Support\ProviderRegistry;
use Spectra\Support\Value;
use stdClass;

/**
 * The trackable's spend for a shared dashboard's Costs page. Spend covers
 * successful calls; the request count covers every call.
 */
class GetDashboardCosts
{
    /** Models listed. */
    private const int MODELS = 10;

    /**
     * Create a new get dashboard costs action instance.
     */
    public function __construct(
        private readonly ProviderRegistry $providers,
    ) {}

    /**
     * Get the trackable's total, its spend per day, and the biggest providers, models and types.
     */
    public function __invoke(DashboardScope $scope, DateRange $dateRange): DashboardCostsResponse
    {
        /** @var stdClass $totals */
        $totals = $scope->calls($dateRange)->toBase()
            ->selectRaw('COUNT(*) as requests')
            ->selectRaw(DashboardScope::COST_SQL.' as cost')
            ->first();

        return new DashboardCostsResponse(
            total_cost: Value::float($totals->cost),
            total_requests: Value::int($totals->requests),
            by_date: $scope->calls($dateRange)->successful()->toBase()
                ->selectRaw('DATE(created_at) as day')
                ->selectRaw(DashboardScope::COST_SQL.' as cost')
                ->groupBy('day')
                ->orderBy('day')
                ->get()
                ->map(fn (stdClass $row): array => ['date' => Date::parse(Value::string($row->day))->toDateString(), 'cost' => Value::float($row->cost)])
                ->all(),
            by_provider: $scope->calls($dateRange)->toBase()
                ->select('provider')
                ->selectRaw('COUNT(*) as requests')
                ->selectRaw(DashboardScope::COST_SQL.' as cost')
                ->groupBy('provider')
                ->orderByDesc('cost')
                ->get()
                ->map(fn (stdClass $row): array => [
                    'provider' => $row->provider,
                    'provider_name' => $row->provider === null ? null : $this->providers->displayName(Value::string($row->provider)),
                    'requests' => Value::int($row->requests),
                    'cost' => Value::float($row->cost),
                ])
                ->all(),
            by_model: $scope->calls($dateRange)->toBase()
                ->select('provider', 'model')
                ->selectRaw('COUNT(*) as requests')
                ->selectRaw(DashboardScope::COST_SQL.' as cost')
                ->groupBy('provider', 'model')
                ->orderByDesc('cost')
                ->limit(self::MODELS)
                ->get()
                ->map(fn (stdClass $row): array => [
                    'provider' => $row->provider,
                    'provider_name' => $row->provider === null ? null : $this->providers->displayName(Value::string($row->provider)),
                    'model' => Value::string($row->model),
                    'requests' => Value::int($row->requests),
                    'cost' => Value::float($row->cost),
                ])
                ->all(),
            by_model_type: $scope->calls($dateRange)->toBase()
                ->select('model_type')
                ->selectRaw(DashboardScope::COST_SQL.' as cost')
                ->groupBy('model_type')
                ->orderByDesc('cost')
                ->get()
                ->map(fn (stdClass $row): array => [
                    'model_type' => Value::string($row->model_type ?? 'unknown'),
                    'label' => ModelType::labelFor(Value::stringOrNull($row->model_type)),
                    'cost' => Value::float($row->cost),
                ])
                ->all(),
        );
    }
}

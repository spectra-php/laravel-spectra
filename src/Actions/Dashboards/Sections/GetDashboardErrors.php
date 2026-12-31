<?php

declare(strict_types=1);

namespace Spectra\Actions\Dashboards\Sections;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Schema;
use Spectra\Data\Responses\DashboardErrorsResponse;
use Spectra\Models\SpectraRequest;
use Spectra\Support\Dashboards\DashboardScope;
use Spectra\Support\DateRange;
use Spectra\Support\Value;
use stdClass;

/**
 * The trackable's failures for a shared dashboard, grouped by cause. Provider
 * error messages and error types can hold internal details, such as an exception's
 * class, so they are sent only on a dashboard that shows messages. No groups until
 * the error fingerprint migration runs.
 */
class GetDashboardErrors
{
    /** Groups listed. */
    private const int LIMIT = 50;

    /** Models listed per group. */
    private const int MODELS = 3;

    /** Days in each group's trend. */
    private const int TREND_DAYS = 14;

    /**
     * Get the trackable's failure totals and groups in the date range.
     */
    public function __invoke(DashboardScope $scope, DateRange $dateRange, bool $showMessages): DashboardErrorsResponse
    {
        /** @var stdClass $totals */
        $totals = $scope->calls($dateRange)->toBase()
            ->selectRaw('COUNT(*) as requests')
            ->selectRaw(DashboardScope::FAILED_SQL.' as failed')
            ->first();

        $requests = Value::int($totals->requests);
        $failed = Value::int($totals->failed);

        return new DashboardErrorsResponse(
            request_count: $requests,
            failed_count: $failed,
            error_rate: $requests > 0 ? round($failed / $requests, 4) : 0.0,
            groups: $this->isMigrated() ? $this->groups($scope, $dateRange, $failed, $showMessages) : [],
        );
    }

    /**
     * Get the groups with the most failures in the period.
     *
     * @return array<int, array<string, mixed>>
     */
    private function groups(DashboardScope $scope, DateRange $dateRange, int $failed, bool $showMessages): array
    {
        $failures = fn (?DateRange $range = null): Builder => $scope->calls($range ?? $dateRange)->failed()->whereNotNull('error_fingerprint');

        $rows = $failures()->toBase()
            ->select('error_fingerprint')
            ->selectRaw('COUNT(*) as failures, MIN(created_at) as first_seen_at, MAX(created_at) as last_seen_at')
            ->groupBy('error_fingerprint')
            ->orderByDesc('failures')
            ->limit(self::LIMIT)
            ->get();

        $trends = $this->trends($failures, $dateRange, $rows->map(fn (stdClass $row): string => Value::string($row->error_fingerprint))->all());

        return $rows
            ->map(function (stdClass $row) use ($failures, $trends, $failed, $showMessages): array {
                $fingerprint = Value::string($row->error_fingerprint);
                $inGroup = fn (): Builder => $failures()->where('error_fingerprint', $fingerprint);

                /** @var SpectraRequest $latest */
                $latest = $inGroup()
                    ->select(['id', 'provider', 'status_code', 'error_type', ...($showMessages ? ['error_message'] : []), 'created_at'])
                    ->latest('created_at')
                    ->orderByDesc('id')
                    ->firstOrFail();

                return [
                    'fingerprint' => $fingerprint,
                    'provider' => $latest->provider,
                    'status_code' => $latest->status_code,
                    'error_type' => $showMessages ? $latest->error_type : null,
                    'message' => $showMessages ? $latest->error_message : null,
                    'failure_count' => Value::int($row->failures),
                    'share' => $failed > 0 ? round(Value::int($row->failures) / $failed, 4) : 0.0,
                    'models' => $inGroup()->toBase()
                        ->select('model')
                        ->selectRaw('COUNT(*) as failures')
                        ->groupBy('model')
                        ->orderByDesc('failures')
                        ->limit(self::MODELS)
                        ->get()
                        ->map(fn (stdClass $model): array => ['model' => Value::string($model->model), 'count' => Value::int($model->failures)])
                        ->all(),
                    'first_seen_at' => Date::parse(Value::string($row->first_seen_at))->toIso8601String(),
                    'last_seen_at' => Date::parse(Value::string($row->last_seen_at))->toIso8601String(),
                    'trend' => $trends[$fingerprint],
                ];
            })
            ->all();
    }

    /**
     * Get each group's failures per day over the last days of the period, oldest
     * first, with days without failures as 0.
     *
     * @param  callable(?DateRange): Builder<SpectraRequest>  $failures
     * @param  array<int, string>  $fingerprints
     * @return array<string, array<int, int>>
     */
    private function trends(callable $failures, DateRange $dateRange, array $fingerprints): array
    {
        $end = ($dateRange->end ?? Date::now())->copy()->startOfDay();
        $start = $end->copy()->subDays(self::TREND_DAYS - 1);

        if ($dateRange->start instanceof CarbonInterface && $dateRange->start->greaterThan($start)) {
            $start = $dateRange->start->copy()->startOfDay();
        }

        $days = collect(range(0, (int) $start->diffInDays($end)))->map(fn (int $offset) => $start->copy()->addDays($offset)->toDateString());

        $counts = $failures(new DateRange($start, $end->copy()->endOfDay()))->toBase()
            ->whereIn('error_fingerprint', $fingerprints)
            ->select('error_fingerprint')
            ->selectRaw('DATE(created_at) as day, COUNT(*) as failures')
            ->groupBy('error_fingerprint', 'day')
            ->get()
            ->mapWithKeys(fn (stdClass $row): array => [Value::string($row->error_fingerprint).'|'.Date::parse(Value::string($row->day))->toDateString() => Value::int($row->failures)]);

        return collect($fingerprints)
            ->mapWithKeys(fn (string $fingerprint): array => [$fingerprint => $days->map(fn (string $day) => $counts->get("{$fingerprint}|{$day}", 0))->all()])
            ->all();
    }

    /**
     * Determine if the error fingerprint migration has run.
     */
    private function isMigrated(): bool
    {
        return rescue(
            fn () => Schema::connection((new SpectraRequest)->getConnectionName())->hasColumn('spectra_requests', 'error_fingerprint'),
            rescue: false,
            report: false,
        );
    }
}

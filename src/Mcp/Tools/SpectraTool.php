<?php

declare(strict_types=1);

namespace Spectra\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Tool;
use Spectra\Enums\DashboardPeriod;
use Spectra\Support\DateRange;
use Spectra\Support\Value;

/**
 * What every Spectra MCP tool shares: the `viewSpectra` gate, the period
 * inputs the dashboard takes, and costs and long text shaped for an agent.
 */
abstract class SpectraTool extends Tool
{
    /** The longest text a tool returns in one field unless the agent asks for more. */
    protected const MAX_CHARS = 4000;

    /**
     * Determine if the caller may use the tool: the same gate as the dashboard.
     */
    public function shouldRegister(Request $request): bool
    {
        return Gate::forUser($request->user())->allows('viewSpectra');
    }

    /**
     * Get the period inputs every tool that reads a period takes.
     *
     * @return array<string, mixed>
     */
    protected function periodSchema(JsonSchema $schema): array
    {
        return [
            'period' => $schema->string()
                ->enum($this->periods())
                ->description('A preset period up to now. Ignored when start_date and end_date are given. Defaults to month (this calendar month).'),
            'start_date' => $schema->string()
                ->format('date')
                ->description("The first day, YYYY-MM-DD, in the app's timezone. Give it with end_date."),
            'end_date' => $schema->string()
                ->format('date')
                ->description('The last day, YYYY-MM-DD, included in full. Give it with start_date.'),
        ];
    }

    /**
     * Get the validation rules of the period inputs.
     *
     * @return array<string, mixed>
     */
    protected function periodRules(): array
    {
        return [
            'period' => ['nullable', Rule::in($this->periods())],
            'start_date' => ['nullable', 'required_with:end_date', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'required_with:start_date', 'date_format:Y-m-d'],
        ];
    }

    /**
     * Get the preset periods an agent may ask for: the dashboard's, and `all`.
     *
     * @return array<int, string>
     */
    protected function periods(): array
    {
        return [...array_map(fn (DashboardPeriod $period): string => $period->value, DashboardPeriod::cases()), 'all'];
    }

    /**
     * Get the date range the period inputs ask for, read as the dashboard reads its own.
     */
    protected function dateRange(Request $request): DateRange
    {
        return DateRange::fromRequest($this->dashboardRequest($request->all(['period', 'start_date', 'end_date'])));
    }

    /**
     * Build a dashboard request from the given query values, for the Actions that read the dashboard's filters.
     *
     * @param  array<string, mixed>  $query
     */
    protected function dashboardRequest(array $query): HttpRequest
    {
        return new HttpRequest(array_filter($query, fn (mixed $value): bool => $value !== null && $value !== ''));
    }

    /**
     * Describe a date range for the agent: its first and last day and the timezone they are in.
     *
     * @return array{start: string|null, end: string, timezone: string}
     */
    protected function describeRange(DateRange $dateRange): array
    {
        return [
            'start' => $dateRange->start?->toDateString(),
            'end' => ($dateRange->end ?? now())->toDateString(),
            'timezone' => Value::string(config('app.timezone', 'UTC')),
        ];
    }

    /**
     * Describe a cost for the agent: the cents and the amount as the dashboard shows it.
     *
     * @return array{cents: float, formatted: string}
     */
    protected function cost(float $cents): array
    {
        return ['cents' => round($cents, 6), 'formatted' => $this->formatCost($cents)];
    }

    /**
     * Format cents as the dashboard does: two decimals from 1, four below, and a floor for less.
     */
    protected function formatCost(float $cents): string
    {
        $symbol = Value::string(config('spectra.costs.currency_symbol', '$'));
        $amount = $cents / 100;

        if ($amount > 0 && $amount < 0.0001) {
            return "<{$symbol}0.0001";
        }

        return $symbol.number_format($amount, $amount >= 1 || $amount === 0.0 ? 2 : 4);
    }

    /**
     * Cut every string in the value to the given length, saying how much was left out.
     */
    protected function truncate(mixed $value, int $maxChars): mixed
    {
        if (is_array($value)) {
            return array_map(fn (mixed $item): mixed => $this->truncate($item, $maxChars), $value);
        }

        if (! is_string($value) || Str::length($value) <= $maxChars) {
            return $value;
        }

        $left = Str::length($value) - $maxChars;

        return Str::substr($value, 0, $maxChars)."… [{$left} more characters]";
    }
}

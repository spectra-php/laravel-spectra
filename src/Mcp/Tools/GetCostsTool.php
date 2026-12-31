<?php

declare(strict_types=1);

namespace Spectra\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Spectra\Actions\Costs\GetCostSummary;
use Spectra\Support\Value;

/**
 * What the app spent on AI in a period ("how much did we spend in
 * September?"), narrowed to a model, provider, trackable or tag, and broken
 * down by model, provider, trackable, day or month when asked.
 */
#[Name(value: 'get-costs')]
#[Description(value: 'Get what the app spent on AI calls in a period: the total, the number of calls, failed calls and calls without a price, optionally for one model, provider, user (trackable) or tag, and broken down by model, provider, trackable, day or month. For a month such as September, pass its first and last day.')]
#[IsReadOnly]
#[IsIdempotent]
class GetCostsTool extends SpectraTool
{
    /**
     * Get the tool's inputs.
     *
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->periodSchema($schema),
            'model' => $schema->string()->description('Only this model, by its exact name.'),
            'provider' => $schema->string()->description('Only this provider, such as openai or anthropic.'),
            'trackable_type' => $schema->string()->description('Only this trackable\'s calls: its morph class, such as App\\Models\\User. Give it with trackable_id.'),
            'trackable_id' => $schema->string()->description("The trackable's id."),
            'tag' => $schema->string()->description('Only calls with this tag. Slower on large tables: it reads the calls, not the daily totals.'),
            'group_by' => $schema->string()->enum(GetCostSummary::GROUPS)->description('Break the total down by model, provider, trackable (most expensive first), day or month (in date order).'),
            'limit' => $schema->integer()->min(1)->max(100)->description('The most groups for model, provider and trackable; 20 by default.'),
        ];
    }

    /**
     * Get the period's cost and counts, and the breakdown when asked for.
     */
    public function handle(Request $request, GetCostSummary $getCostSummary): ResponseFactory
    {
        $request->validate([
            ...$this->periodRules(),
            'model' => ['nullable', 'string', 'max:255'],
            'provider' => ['nullable', 'string', 'max:255'],
            'trackable_type' => ['nullable', 'string', 'max:255', 'required_with:trackable_id'],
            'trackable_id' => ['nullable', 'string', 'max:255', 'required_with:trackable_type'],
            'tag' => ['nullable', 'string', 'max:255'],
            'group_by' => ['nullable', Rule::in(GetCostSummary::GROUPS)],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $dateRange = $this->dateRange($request);
        $summary = $getCostSummary(
            dateRange: $dateRange,
            model: $this->filledString($request, 'model'),
            provider: $this->filledString($request, 'provider'),
            trackableType: $this->filledString($request, 'trackable_type'),
            trackableId: $this->filledString($request, 'trackable_id'),
            tag: $this->filledString($request, 'tag'),
            groupBy: $this->filledString($request, 'group_by'),
            limit: Value::int($request->get('limit') ?? 20),
        );

        return Response::structured([
            'range' => $this->describeRange($dateRange),
            'currency' => Value::string(config('spectra.costs.currency', 'USD')),
            'total' => $this->cost($summary->cost_in_cents),
            'requests' => $summary->requests,
            'failed_requests' => $summary->failed_requests,
            'unpriced_requests' => $summary->unpriced_requests,
            'groups' => array_map(fn (array $group): array => [
                ...Arr::except($group, 'cost_in_cents'),
                'cost' => $this->cost(Value::float($group['cost_in_cents'])),
            ], $summary->groups),
            'note' => 'The total covers successful calls only. Failed calls cost nothing, and calls whose model has no price are recorded at 0.',
        ]);
    }

    /**
     * Get a string input, or null when it is missing or empty.
     */
    protected function filledString(Request $request, string $key): ?string
    {
        $value = $request->get($key);

        return is_string($value) && filled($value) ? $value : null;
    }
}

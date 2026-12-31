<?php

declare(strict_types=1);

namespace Spectra\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Spectra\Actions\Requests\GetFilteredRequests;
use Spectra\Models\SpectraRequest;
use Spectra\Support\Value;

/**
 * Finds recorded AI calls by period, provider, model, status, trackable, tag,
 * trace or conversation, as the dashboard's requests list does, and lists
 * them without their prompts and replies.
 */
#[Name(value: 'search-requests')]
#[Description(value: 'Find recorded AI calls (requests) by period, provider, model, status, user (trackable), tag, trace or conversation. Returns short rows without prompts or replies; use get-request for one call in full.')]
#[IsReadOnly]
#[IsIdempotent]
class SearchRequestsTool extends SpectraTool
{
    /** The tool's sort names => the requests list's sort columns. */
    protected const SORTS = [
        'newest' => 'created_at',
        'cost' => 'total_cost_in_cents',
        'latency' => 'latency_ms',
        'tokens' => 'total_tokens',
    ];

    /**
     * Get the tool's inputs.
     *
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            ...$this->periodSchema($schema),
            'provider' => $schema->string()->description('The provider slug, such as openai, anthropic or google.'),
            'model' => $schema->string()->description('Part of the model name, such as gpt-6 or claude.'),
            'status' => $schema->string()->enum(['success', 'error'])->description('Only successful calls, or only failed ones.'),
            'trackable_type' => $schema->string()->description('The trackable\'s morph class, such as App\\Models\\User. Give it with trackable_id.'),
            'trackable_id' => $schema->string()->description("The trackable's id."),
            'tag' => $schema->string()->description('Only calls with this tag.'),
            'trace_id' => $schema->string()->description('Only the calls of this trace.'),
            'conversation_id' => $schema->string()->description('Only the calls of this conversation.'),
            'sort' => $schema->string()->enum(array_keys(self::SORTS))->description('newest (the default), or the highest cost, latency or tokens first.'),
            'limit' => $schema->integer()->min(1)->max(50)->description('How many calls to return; 20 by default.'),
        ];
    }

    /**
     * Find the calls matching the filters.
     */
    public function handle(Request $request, GetFilteredRequests $getFilteredRequests): ResponseFactory
    {
        $request->validate([
            ...$this->periodRules(),
            'provider' => ['nullable', 'string', 'max:255'],
            'model' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', Rule::in(['success', 'error'])],
            'trackable_type' => ['nullable', 'string', 'max:255', 'required_with:trackable_id'],
            'trackable_id' => ['nullable', 'string', 'max:255', 'required_with:trackable_type'],
            'tag' => ['nullable', 'string', 'max:255'],
            'trace_id' => ['nullable', 'string', 'max:255'],
            'conversation_id' => ['nullable', 'string', 'max:255'],
            'sort' => ['nullable', Rule::in(array_keys(self::SORTS))],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $dateRange = $this->dateRange($request);
        $page = $getFilteredRequests($this->dashboardRequest([
            ...$request->all(['provider', 'model', 'status', 'trackable_type', 'trackable_id', 'tag', 'trace_id', 'conversation_id']),
            'sort_by' => self::SORTS[Value::string($request->get('sort') ?? 'newest')],
            'sort_dir' => 'desc',
            'per_page' => $request->get('limit') ?? 20,
        ]), $dateRange);

        /** @var array<int, SpectraRequest> $calls */
        $calls = $page->paginator->items();

        return Response::structured([
            'range' => $this->describeRange($dateRange),
            'total' => $page->paginator->total(),
            'total_is_estimate' => $page->totalIsEstimate,
            'requests' => array_map(fn (SpectraRequest $call): array => [
                'id' => $call->id,
                'created_at' => $call->created_at?->toIso8601String(),
                'provider' => $call->provider,
                'model' => $call->model,
                'model_type' => $call->model_type,
                'status_code' => $call->status_code,
                'error_type' => $call->error_type,
                'prompt_tokens' => $call->prompt_tokens,
                'completion_tokens' => $call->completion_tokens,
                'cost' => $this->cost($call->total_cost_in_cents),
                'latency_ms' => $call->latency_ms,
                'trace_id' => $call->trace_id,
                'trackable_type' => $call->trackable_type,
                'trackable_id' => $call->trackable_id,
                'tags' => $call->relationLoaded('tags') ? $call->tags->pluck('name')->all() : [],
            ], $calls),
        ]);
    }
}

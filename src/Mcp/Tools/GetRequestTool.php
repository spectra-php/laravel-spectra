<?php

declare(strict_types=1);

namespace Spectra\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Arr;
use JsonException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Spectra\Actions\Requests\GetRequestDetails;
use Spectra\Models\SpectraRequest;
use Spectra\Support\MessageTextExtractor;
use Spectra\Support\Value;

/**
 * One recorded AI call in full: what was sent, what came back, its tokens,
 * cost, timing and error, as the dashboard's request page shows it. Long
 * text is cut at `max_chars`, so a large payload can't flood the agent.
 */
#[Name(value: 'get-request')]
#[Description(value: 'Get one recorded AI call in full: the last user message and the reply as text, the stored request and response bodies, tokens, cost, latency, error, tags, metadata and its trace. Long text is cut at max_chars.')]
#[IsReadOnly]
#[IsIdempotent]
class GetRequestTool extends SpectraTool
{
    /** The stored columns the agent gets, besides the texts, bodies and cost. */
    protected const FIELDS = [
        'id', 'created_at', 'provider', 'model', 'snapshot', 'model_type', 'endpoint',
        'status_code', 'error_type', 'error_message', 'finish_reason',
        'prompt_tokens', 'completion_tokens', 'reasoning_tokens', 'cached_tokens', 'cache_write_tokens',
        'pricing_tier', 'latency_ms', 'time_to_first_token_ms', 'is_streaming', 'is_reasoning', 'reasoning_effort',
        'has_tool_calls', 'tool_call_counts', 'trace_id', 'conversation_id', 'conversation_turn',
        'prompt_name', 'prompt_version', 'trackable_type', 'trackable_id', 'metadata', 'tags',
        'image_urls', 'audio_url',
    ];

    /**
     * Get the tool's inputs.
     *
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->string()->format('uuid')->description('The request id, from search-requests, get-trace or get-errors.')->required(),
            'max_chars' => $schema->integer()->min(200)->max(50000)->description('The longest text returned in one field; '.self::MAX_CHARS.' by default.'),
        ];
    }

    /**
     * Get the call with its texts, bodies and numbers.
     */
    public function handle(Request $request, GetRequestDetails $getRequestDetails, MessageTextExtractor $extractor): Response|ResponseFactory
    {
        $request->validate([
            'id' => ['required', 'uuid'],
            'max_chars' => ['nullable', 'integer', 'min:200', 'max:50000'],
        ]);

        $id = Value::string($request->get('id'));
        $maxChars = Value::int($request->get('max_chars') ?? self::MAX_CHARS);
        $call = SpectraRequest::query()->find($id);

        if ($call === null) {
            return Response::error("No recorded request has the id {$id}.");
        }

        $details = $getRequestDetails($id)->data;
        $trace = is_array($details['trace'] ?? null) ? $details['trace'] : null;

        return Response::structured(Value::map($this->truncate([
            ...Arr::only($details, self::FIELDS),
            'cost' => $this->cost(Value::float($details['total_cost_in_cents'] ?? 0)),
            'prompt_text' => $extractor->prompt($call->request),
            'reply_text' => $extractor->reply($call),
            'request_body' => $this->encode($call->request),
            'response_body' => $this->encode($call->response),
            'trace' => $trace === null ? null : Arr::only($trace, ['trace_id', 'request_count', 'failed_count', 'position']),
        ], $maxChars)));
    }

    /**
     * Encode a stored body as JSON text, or null when it wasn't stored.
     */
    protected function encode(mixed $body): ?string
    {
        if (blank($body)) {
            return null;
        }

        // The body came from the provider: one that can't be encoded is left out, not an error.
        try {
            return json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (JsonException) {
            return null;
        }
    }
}

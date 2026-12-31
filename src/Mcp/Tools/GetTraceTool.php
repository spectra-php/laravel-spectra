<?php

declare(strict_types=1);

namespace Spectra\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Spectra\Actions\Traces\GetTraceDetails;
use Spectra\Data\Responses\TraceDetailsResponse;
use Spectra\Support\Value;

/**
 * One trace: the AI calls and spans of one piece of work in the order they
 * ran, with their totals, as the dashboard's trace timeline shows them.
 */
#[Name(value: 'get-trace')]
#[Description(value: "Get one trace: the AI calls and spans made for one piece of work (an HTTP request, a job, an agent run) in the order they ran, with the trace's cost, tokens and duration. Use get-request for a call's prompt and reply.")]
#[IsReadOnly]
#[IsIdempotent]
class GetTraceTool extends SpectraTool
{
    /** The most calls a trace returns; the requests list has the rest. */
    protected const CALL_LIMIT = 100;

    /**
     * Get the tool's inputs.
     *
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'trace_id' => $schema->string()->description('The trace id, from search-requests or get-request.')->required(),
            'max_chars' => $schema->integer()->min(200)->max(50000)->description('The longest text returned in one field; '.self::MAX_CHARS.' by default.'),
        ];
    }

    /**
     * Get the trace's calls, spans and totals.
     */
    public function handle(Request $request, GetTraceDetails $getTraceDetails): Response|ResponseFactory
    {
        $request->validate([
            'trace_id' => ['required', 'string', 'max:255'],
            'max_chars' => ['nullable', 'integer', 'min:200', 'max:50000'],
        ]);

        $traceId = Value::string($request->get('trace_id'));
        $trace = $getTraceDetails($traceId, null, self::CALL_LIMIT);

        if (! $trace instanceof TraceDetailsResponse) {
            return Response::error("No recorded calls belong to the trace {$traceId}.");
        }

        if (! $trace->migrated) {
            return Response::error("Traces need Spectra's latest migrations. Run `php artisan migrate`.");
        }

        return Response::structured(Value::map($this->truncate([
            ...$trace->toArray(),
            'total_cost' => $this->cost($trace->total_cost_in_cents),
        ], Value::int($request->get('max_chars') ?? self::MAX_CHARS))));
    }
}

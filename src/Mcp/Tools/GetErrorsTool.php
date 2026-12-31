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
use Spectra\Actions\Errors\GetErrorGroups;
use Spectra\Support\Value;

/**
 * The period's failed AI calls, grouped by what went wrong, as the
 * dashboard's errors screen shows them.
 */
#[Name(value: 'get-errors')]
#[Description(value: "Get the failed AI calls of a period, grouped by what went wrong: each group's error, how often it happened, and the calls to look at. Use get-request on one of them for the details.")]
#[IsReadOnly]
#[IsIdempotent]
class GetErrorsTool extends SpectraTool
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
            'max_chars' => $schema->integer()->min(200)->max(50000)->description('The longest text returned in one field; '.self::MAX_CHARS.' by default.'),
        ];
    }

    /**
     * Get the failure totals and the groups of similar failures.
     */
    public function handle(Request $request, GetErrorGroups $getErrorGroups): ResponseFactory
    {
        $request->validate([
            ...$this->periodRules(),
            'max_chars' => ['nullable', 'integer', 'min:200', 'max:50000'],
        ]);

        $dateRange = $this->dateRange($request);

        return Response::structured(Value::map($this->truncate([
            'range' => $this->describeRange($dateRange),
            ...$getErrorGroups($dateRange)->toArray(),
        ], Value::int($request->get('max_chars') ?? self::MAX_CHARS))));
    }
}

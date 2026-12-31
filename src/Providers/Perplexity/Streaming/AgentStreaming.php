<?php

declare(strict_types=1);

namespace Spectra\Providers\Perplexity\Streaming;

use Spectra\Data\TokenMetrics;
use Spectra\Providers\Concerns\OpenAiCompatibleResponsesStreaming;
use Spectra\Providers\Perplexity\Handlers\AgentHandler;
use Spectra\Support\Value;

/**
 * Perplexity Agent API stream (`response.*` server-sent events). The usage of
 * the terminal event also reports the cost and the hosted tool calls.
 */
class AgentStreaming extends OpenAiCompatibleResponsesStreaming
{
    /**
     * Create a new Agent API stream handler instance.
     */
    public function __construct(
        protected AgentHandler $handler,
    ) {}

    /**
     * Merge the tokens, reported cost and tool calls of a terminal event into the usage.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $currentUsage
     * @return array<string, mixed>
     */
    public function usage(array $data, array $currentUsage): array
    {
        $usage = $this->terminalResponse($data)['usage'] ?? null;

        if (! is_array($usage)) {
            return $currentUsage;
        }

        $merged = parent::usage($data, $currentUsage);
        $cost = $this->handler->costFromUsage(Value::map($usage));
        $toolCalls = $this->handler->toolCallsFromUsage(Value::map($usage));

        if ($cost !== null) {
            $merged['reported_cost_in_cents'] = $cost;
        }

        if ($toolCalls !== []) {
            $merged['tool_calls'] = $toolCalls;
        }

        return $merged;
    }

    /**
     * Get the response id of any event, and the model of a terminal one.
     *
     * With an effort level, the first events name that level (`fast`) as
     * their model; only the terminal event names the model that answered.
     *
     * @param  array<string, mixed>  $data
     * @return array{model?: string|null, id?: string|null}|null
     */
    public function model(array $data): ?array
    {
        $result = parent::model($data) ?? [];

        if ($this->terminalResponse($data) === []) {
            unset($result['model']);
        }

        return $result !== [] ? $result : null;
    }

    /**
     * Normalise the usage object of a terminal event, as the agent handler does.
     *
     * @param  array<string, mixed>  $usage
     */
    protected function tokensFromUsage(array $usage): TokenMetrics
    {
        return $this->handler->tokensFromUsage($usage);
    }
}

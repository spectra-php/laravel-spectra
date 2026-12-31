<?php

declare(strict_types=1);

namespace Spectra\Providers\XAi\Streaming;

use Spectra\Data\TokenMetrics;
use Spectra\Providers\Concerns\OpenAiCompatibleResponsesStreaming;
use Spectra\Providers\XAi\Handlers\ResponsesHandler;
use Spectra\Providers\XAi\XAiUsage;
use Spectra\Support\Value;

/**
 * xAI Responses API stream (`response.*` server-sent events). The usage of
 * the terminal event also reports the cost and the server-side tool calls.
 */
class ResponsesStreaming extends OpenAiCompatibleResponsesStreaming
{
    /**
     * Create a new xAI Responses stream handler instance.
     */
    public function __construct(
        protected ResponsesHandler $handler,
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
        $cost = XAiUsage::costInCents(Value::map($usage));
        $toolCalls = XAiUsage::toolCalls(Value::map($usage));

        if ($cost !== null) {
            $merged['reported_cost_in_cents'] = $cost;
        }

        if (filled($toolCalls)) {
            $merged['tool_calls'] = $toolCalls;
        }

        return $merged;
    }

    /**
     * Normalise the usage object of a terminal event, as the xAI handler does.
     *
     * @param  array<string, mixed>  $usage
     */
    protected function tokensFromUsage(array $usage): TokenMetrics
    {
        return $this->handler->tokensFromUsage($usage);
    }
}

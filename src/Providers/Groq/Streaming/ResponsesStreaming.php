<?php

declare(strict_types=1);

namespace Spectra\Providers\Groq\Streaming;

use Spectra\Data\TokenMetrics;
use Spectra\Providers\Concerns\OpenAiCompatibleResponsesStreaming;
use Spectra\Providers\Groq\Handlers\ResponsesHandler;

/**
 * Groq Responses API stream (`response.*` server-sent events).
 */
class ResponsesStreaming extends OpenAiCompatibleResponsesStreaming
{
    /**
     * Create a new Groq Responses stream handler instance.
     */
    public function __construct(
        protected ResponsesHandler $handler,
    ) {}

    /**
     * Normalise the usage object of a terminal event, as the Groq handler does.
     *
     * @param  array<string, mixed>  $usage
     */
    protected function tokensFromUsage(array $usage): TokenMetrics
    {
        return $this->handler->tokensFromUsage($usage);
    }
}

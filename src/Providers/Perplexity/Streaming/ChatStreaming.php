<?php

declare(strict_types=1);

namespace Spectra\Providers\Perplexity\Streaming;

use Spectra\Providers\Concerns\OpenAiCompatibleStreaming;
use Spectra\Providers\Perplexity\Handlers\ChatHandler;

/**
 * Perplexity Sonar stream. Every chunk carries the usage so far, with a zero
 * cost until the last one, so the last chunk's usage wins.
 */
class ChatStreaming extends OpenAiCompatibleStreaming
{
    /**
     * Create a new Sonar stream handler instance.
     */
    public function __construct(
        protected ChatHandler $sonar,
    ) {
        parent::__construct($sonar);
    }

    /**
     * Merge a chunk's usage into the usage so far, with the searches it ran.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $currentUsage
     * @return array<string, mixed>
     */
    public function usage(array $data, array $currentUsage): array
    {
        $merged = parent::usage($data, $currentUsage);
        $toolCalls = $this->sonar->toolCallsFromUsage($this->sonar->usageFrom($data) ?? []);

        return $toolCalls === [] ? $merged : [...$merged, 'tool_calls' => $toolCalls];
    }
}

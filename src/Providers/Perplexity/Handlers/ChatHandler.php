<?php

declare(strict_types=1);

namespace Spectra\Providers\Perplexity\Handlers;

use Spectra\Data\Metrics;
use Spectra\Data\TokenMetrics;
use Spectra\Providers\Concerns\OpenAiCompatibleChatHandler;
use Spectra\Providers\Perplexity\Concerns\ReadsReportedCost;
use Spectra\Providers\Perplexity\Streaming\ChatStreaming;
use Spectra\Support\Payload;
use Spectra\Support\Tracking\StreamHandler;

/**
 * Perplexity Sonar chat completions (`/chat/completions`, also served as
 * `/v1/sonar`).
 *
 * Sonar Deep Research bills its reasoning tokens and the tokens of the pages
 * it cites as separate items, outside `completion_tokens` and
 * `prompt_tokens`, so they are added to the output and the input. The
 * reported cost also holds the per-request and per-search fees.
 */
class ChatHandler extends OpenAiCompatibleChatHandler
{
    use ReadsReportedCost;

    /**
     * Get the chat completion endpoint paths.
     */
    public function endpoints(): array
    {
        return ['/chat/completions', '/v1/sonar'];
    }

    /**
     * Get the chat metrics, with the searches Sonar ran counted as tool calls.
     *
     * @param  array<string, mixed>  $requestData
     * @param  array<string, mixed>  $responseData
     */
    public function extractMetrics(array $requestData, array $responseData): Metrics
    {
        $metrics = parent::extractMetrics($requestData, $responseData);

        return new Metrics(
            tokens: $metrics->tokens,
            toolCalls: $this->toolCallsFromUsage($this->usageFrom($responseData) ?? []),
            reportedCostInCents: $metrics->reportedCostInCents,
        );
    }

    /**
     * Normalise a Sonar usage object, adding the citation tokens to the input.
     *
     * @param  array<string, mixed>  $usage
     */
    public function tokensFromUsage(array $usage): TokenMetrics
    {
        $tokens = parent::tokensFromUsage($usage);

        return new TokenMetrics(
            promptTokens: $tokens->promptTokens + Payload::int($usage['citation_tokens'] ?? null),
            completionTokens: $tokens->completionTokens,
            reasoningTokens: $tokens->reasoningTokens,
        );
    }

    /**
     * Get the number of searches a Sonar request ran, when it reports one.
     *
     * @param  array<string, mixed>  $usage
     * @return array<string, int>
     */
    public function toolCallsFromUsage(array $usage): array
    {
        $searches = Payload::int($usage['num_search_queries'] ?? null);

        return $searches > 0 ? ['web_search' => $searches] : [];
    }

    /**
     * Determine if reasoning tokens come on top of `completion_tokens`, which they do.
     */
    protected function reasoningTokensAreSeparate(): bool
    {
        return true;
    }

    /**
     * Get the cost Perplexity reports for the request, in US cents.
     *
     * @param  array<string, mixed>  $usage
     * @param  array<string, mixed>  $responseData
     */
    public function reportedCostInCents(array $usage, array $responseData): ?float
    {
        return $this->costFromUsage($usage);
    }

    /**
     * Get the stream handler for a streamed Sonar completion.
     */
    public function streamingHandler(): StreamHandler
    {
        return new ChatStreaming($this);
    }
}

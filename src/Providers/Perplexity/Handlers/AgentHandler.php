<?php

declare(strict_types=1);

namespace Spectra\Providers\Perplexity\Handlers;

use Spectra\Concerns\ExtractsModelField;
use Spectra\Concerns\MatchesEndpoints;
use Spectra\Contracts\ExtractsModelFromResponse;
use Spectra\Contracts\Handler;
use Spectra\Contracts\HasFinishReason;
use Spectra\Contracts\MatchesResponseShape;
use Spectra\Contracts\ReportsJobFailure;
use Spectra\Contracts\SkipsResponse;
use Spectra\Contracts\StreamsResponse;
use Spectra\Data\Metrics;
use Spectra\Data\TokenMetrics;
use Spectra\Enums\ModelType;
use Spectra\Providers\Concerns\OpenAiCompatibleResponses;
use Spectra\Providers\Perplexity\Concerns\ReadsReportedCost;
use Spectra\Providers\Perplexity\Streaming\AgentStreaming;
use Spectra\Support\Payload;
use Spectra\Support\Tracking\StreamHandler;
use Spectra\Support\Value;

/**
 * Perplexity's Agent API (`POST /v1/agent`, which the SDKs call as
 * `/v1/responses`), shaped like OpenAI's Responses API.
 *
 * A request can name an effort level instead of a model, so the model comes
 * from the response. `input_tokens` includes cache reads and writes, and
 * `output_tokens` includes reasoning. Searches and other hosted tools appear
 * as result items rather than call items, so they are counted from
 * `usage.tool_calls_details`; their fees are already in the reported cost.
 */
class AgentHandler implements ExtractsModelFromResponse, Handler, HasFinishReason, MatchesResponseShape, ReportsJobFailure, SkipsResponse, StreamsResponse
{
    use ExtractsModelField;
    use MatchesEndpoints;
    use OpenAiCompatibleResponses;
    use ReadsReportedCost;

    /** Statuses of a background response that has not finished yet. */
    protected const PENDING_STATUSES = ['queued', 'in_progress', 'cancelling'];

    /**
     * Get the model type this handler records.
     */
    public function modelType(): ModelType
    {
        return ModelType::Text;
    }

    /**
     * Get the Agent API endpoint paths.
     */
    public function endpoints(): array
    {
        return ['/v1/agent', '/v1/responses'];
    }

    /**
     * Get the token usage, hosted tool calls and reported cost of an agent response.
     *
     * @param  array<string, mixed>  $requestData
     * @param  array<string, mixed>  $responseData
     */
    public function extractMetrics(array $requestData, array $responseData): Metrics
    {
        $usage = Value::map($responseData['usage'] ?? null);

        return new Metrics(
            tokens: $this->tokensFromUsage($usage),
            toolCalls: $this->toolCallsFromUsage($usage),
            reportedCostInCents: $this->costFromUsage($usage),
        );
    }

    /**
     * Normalise an Agent API usage object to TokenMetrics.
     *
     * @param  array<string, mixed>  $usage
     */
    public function tokensFromUsage(array $usage): TokenMetrics
    {
        $input = is_array($usage['input_tokens_details'] ?? null) ? $usage['input_tokens_details'] : [];

        return new TokenMetrics(
            promptTokens: Payload::int($usage['input_tokens'] ?? null),
            completionTokens: Payload::int($usage['output_tokens'] ?? null),
            cachedTokens: Payload::int($input['cache_read_input_tokens'] ?? $input['cached_tokens'] ?? null),
            reasoningTokens: Payload::int(Value::get($usage, 'output_tokens_details', 'reasoning_tokens')),
            cacheWriteTokens: Payload::int($input['cache_creation_input_tokens'] ?? null),
        );
    }

    /**
     * Get how often each hosted tool ran. The `web_search` tool is reported
     * as `search_web`, and is counted under the name the request uses.
     *
     * @param  array<string, mixed>  $usage
     * @return array<string, int>
     */
    public function toolCallsFromUsage(array $usage): array
    {
        $details = Value::map($usage['tool_calls_details'] ?? null);
        $counts = [];

        foreach ($details as $tool => $detail) {
            $count = is_array($detail) ? Payload::int($detail['invocation'] ?? null) : 0;

            if ($count > 0) {
                $counts[$tool === 'search_web' ? 'web_search' : $tool] = $count;
            }
        }

        return $counts;
    }

    /**
     * Determine if the response is still running and has no final usage yet.
     *
     * @param  array<string, mixed>  $responseData
     */
    public function shouldSkipResponse(array $responseData): bool
    {
        return in_array($responseData['status'] ?? null, self::PENDING_STATUSES, strict: true);
    }

    /**
     * Get the error message of a response that ended `failed`, otherwise null.
     *
     * @param  array<string, mixed>  $responseData
     */
    public function extractFailure(array $responseData): ?string
    {
        if (($responseData['status'] ?? null) !== 'failed') {
            return null;
        }

        $message = Value::stringOrNull(Value::get($responseData, 'error', 'message'));

        return filled($message) ? $message : 'Response failed';
    }

    /**
     * Get the stream handler for a streamed agent response.
     */
    public function streamingHandler(): StreamHandler
    {
        return new AgentStreaming($this);
    }
}

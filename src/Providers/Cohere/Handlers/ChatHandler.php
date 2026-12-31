<?php

declare(strict_types=1);

namespace Spectra\Providers\Cohere\Handlers;

use Spectra\Concerns\ExtractsModelField;
use Spectra\Concerns\MatchesEndpoints;
use Spectra\Contracts\ExtractsModelFromResponse;
use Spectra\Contracts\Handler;
use Spectra\Contracts\HasFinishReason;
use Spectra\Contracts\MatchesResponseShape;
use Spectra\Contracts\StreamsResponse;
use Spectra\Data\Metrics;
use Spectra\Data\TokenMetrics;
use Spectra\Enums\ModelType;
use Spectra\Providers\Cohere\Streaming\ChatStreaming;
use Spectra\Support\Payload;
use Spectra\Support\Tracking\StreamHandler;
use Spectra\Support\Value;

/**
 * Cohere v2 Chat (`POST /v2/chat`), streamed or not.
 *
 * Cohere bills `usage.billed_units`, not the raw `usage.tokens` counts (which
 * include tokens Cohere adds itself), so the billed units are recorded.
 */
class ChatHandler implements ExtractsModelFromResponse, Handler, HasFinishReason, MatchesResponseShape, StreamsResponse
{
    use ExtractsModelField;
    use MatchesEndpoints;

    /**
     * Get the model type Cohere chat requests are recorded as.
     */
    public function modelType(): ModelType
    {
        return ModelType::Text;
    }

    /**
     * Get the Cohere v2 chat endpoint path.
     */
    public function endpoints(): array
    {
        return ['/v2/chat'];
    }

    /**
     * Build the billed token usage of a Cohere chat response.
     *
     * @param  array<string, mixed>  $requestData
     * @param  array<string, mixed>  $responseData
     */
    public function extractMetrics(array $requestData, array $responseData): Metrics
    {
        $usage = Value::map($responseData['usage'] ?? null);

        return new Metrics(tokens: self::tokensFromUsage($usage));
    }

    /**
     * Build the billed tokens of a v2 `usage` object, also used by the stream's `message-end` event.
     *
     * `cached_tokens` are prompt tokens that hit Cohere's cache; Cohere
     * publishes no separate price for them.
     *
     * @param  array<string, mixed>  $usage
     */
    public static function tokensFromUsage(array $usage): TokenMetrics
    {
        $billedUnits = is_array($usage['billed_units'] ?? null) ? $usage['billed_units'] : [];
        $promptTokens = Payload::int($billedUnits['input_tokens'] ?? null);

        return new TokenMetrics(
            promptTokens: $promptTokens,
            completionTokens: Payload::int($billedUnits['output_tokens'] ?? null),
            cachedTokens: min($promptTokens, Payload::int($usage['cached_tokens'] ?? null)),
        );
    }

    /**
     * Get the joined text blocks of a Cohere chat message.
     *
     * @param  array<string, mixed>  $response
     */
    public function extractResponse(array $response): ?string
    {
        $content = Value::get($response, 'message', 'content');

        if (! is_array($content)) {
            return null;
        }

        $texts = [];

        foreach ($content as $block) {
            $text = Value::stringOrNull(Value::get($block, 'text'));

            if (Value::get($block, 'type') === 'text' && filled($text)) {
                $texts[] = $text;
            }
        }

        return filled($texts) ? implode("\n", $texts) : null;
    }

    /**
     * Get the finish reason of a Cohere chat response.
     *
     * @param  array<string, mixed>  $response
     */
    public function extractFinishReason(array $response): ?string
    {
        return Value::stringOrNull($response['finish_reason'] ?? null);
    }

    /**
     * Determine if the body is a Cohere chat response with a message and finish reason.
     *
     * @param  array<string, mixed>  $data
     */
    public function matchesResponse(array $data): bool
    {
        return isset($data['message'], $data['finish_reason']);
    }

    /**
     * Create the stream handler for Cohere chat streams.
     */
    public function streamingHandler(): StreamHandler
    {
        return new ChatStreaming;
    }
}

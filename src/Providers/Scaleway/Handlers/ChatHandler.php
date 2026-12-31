<?php

declare(strict_types=1);

namespace Spectra\Providers\Scaleway\Handlers;

use Spectra\Concerns\MatchesParametricEndpoints;
use Spectra\Data\TokenMetrics;
use Spectra\Providers\Concerns\OpenAiCompatibleChatHandler;
use Spectra\Providers\Scaleway\Streaming\ScalewayStreaming;
use Spectra\Support\Payload;
use Spectra\Support\Tracking\StreamHandler;
use Spectra\Support\Value;

/**
 * Scaleway Generative APIs chat: `chat/completions` and `responses`, streamed
 * or not.
 *
 * Both are served at `/v1/...` (default project) and
 * `/{project_id}/v1/...`. Chat usage is OpenAI-shaped; Responses usage uses
 * `input_tokens` / `output_tokens` with `input_tokens_details` and
 * `output_tokens_details`.
 */
class ChatHandler extends OpenAiCompatibleChatHandler
{
    use MatchesParametricEndpoints;

    /**
     * Get the Scaleway chat completions and responses paths, with or without a project id.
     */
    public function endpoints(): array
    {
        return [
            '/v1/chat/completions',
            '/{project_id}/v1/chat/completions',
            '/v1/responses',
            '/{project_id}/v1/responses',
        ];
    }

    /**
     * Get the usage object of a response or stream chunk.
     *
     * Streamed Responses events carry usage under `response.usage`.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>|null
     */
    public function usageFrom(array $data): ?array
    {
        $usage = $data['usage'] ?? Value::get($data, 'response', 'usage');

        return is_array($usage) ? Value::map($usage) : null;
    }

    /**
     * Build the token usage of a chat completions or Responses API usage object.
     *
     * @param  array<string, mixed>  $usage
     */
    public function tokensFromUsage(array $usage): TokenMetrics
    {
        if (! isset($usage['input_tokens']) && ! isset($usage['output_tokens'])) {
            return parent::tokensFromUsage($usage);
        }

        // Responses API usage.
        return new TokenMetrics(
            promptTokens: Payload::int($usage['input_tokens'] ?? null),
            completionTokens: Payload::int($usage['output_tokens'] ?? null),
            cachedTokens: Payload::int(Value::get($usage, 'input_tokens_details', 'cached_tokens')),
            reasoningTokens: Payload::int(Value::get($usage, 'output_tokens_details', 'reasoning_tokens')),
        );
    }

    /**
     * Get the text of every chat choice or Responses output item.
     *
     * @param  array<string, mixed>  $response
     */
    public function extractResponse(array $response): ?string
    {
        if (is_array($response['choices'] ?? null)) {
            $contents = [];

            foreach ($response['choices'] as $choice) {
                $content = data_get($choice, 'message.content');
                $content = Value::stringOrNull($content ?? data_get($choice, 'text'));

                if (filled($content)) {
                    $contents[] = $content;
                }
            }

            if (filled($contents)) {
                return implode("\n", $contents);
            }
        }

        if (is_array($response['output'] ?? null)) {
            $texts = [];

            foreach ($response['output'] as $outputItem) {
                $contentItems = data_get($outputItem, 'content');

                foreach (is_array($contentItems) ? $contentItems : [] as $contentItem) {
                    $text = Value::stringOrNull(Value::get($contentItem, 'text'));

                    if (filled($text)) {
                        $texts[] = $text;
                    }
                }
            }

            if (filled($texts)) {
                return implode("\n", $texts);
            }
        }

        return null;
    }

    /**
     * Get the first choice's finish reason, or the Responses status.
     *
     * @param  array<string, mixed>  $response
     */
    public function extractFinishReason(array $response): ?string
    {
        $finishReason = data_get($response, 'choices.0.finish_reason');

        return Value::stringOrNull($finishReason ?? $response['status'] ?? null);
    }

    /**
     * Determine if the body is a Scaleway chat completion or response.
     *
     * @param  array<string, mixed>  $data
     */
    public function matchesResponse(array $data): bool
    {
        return in_array($data['object'] ?? null, ['chat.completion', 'response'], strict: true);
    }

    /**
     * Create the stream handler for Scaleway chat and Responses streams.
     */
    public function streamingHandler(): StreamHandler
    {
        return new ScalewayStreaming($this);
    }
}

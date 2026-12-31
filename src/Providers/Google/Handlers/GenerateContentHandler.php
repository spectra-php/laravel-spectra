<?php

declare(strict_types=1);

namespace Spectra\Providers\Google\Handlers;

use Spectra\Concerns\MatchesParametricEndpoints;
use Spectra\Contracts\ExtractsModelFromRequest;
use Spectra\Contracts\ExtractsModelFromResponse;
use Spectra\Contracts\Handler;
use Spectra\Contracts\HasFinishReason;
use Spectra\Contracts\MatchesResponseShape;
use Spectra\Contracts\StreamsResponse;
use Spectra\Data\Metrics;
use Spectra\Enums\ModelType;
use Spectra\Providers\Google\ExtractsModelFromGoogleEndpoint;
use Spectra\Providers\Google\GeminiUsage;
use Spectra\Providers\Google\Streaming\GenerateContentStreaming;
use Spectra\Support\Tracking\StreamHandler;
use Spectra\Support\Value;

/**
 * Gemini `generateContent` / `streamGenerateContent` text responses (the
 * default handler for those endpoints; image and audio responses go to the
 * specialist handlers).
 */
class GenerateContentHandler implements ExtractsModelFromRequest, ExtractsModelFromResponse, Handler, HasFinishReason, MatchesResponseShape, StreamsResponse
{
    use ExtractsModelFromGoogleEndpoint;
    use MatchesParametricEndpoints;

    /**
     * Get the model type this handler records.
     */
    public function modelType(): ModelType
    {
        return ModelType::Text;
    }

    /**
     * Get the generateContent and streamGenerateContent endpoint paths.
     */
    public function endpoints(): array
    {
        return [
            '/{version}/models/{model}:generateContent',
            '/{version}/models/{model}:streamGenerateContent',
        ];
    }

    /**
     * Build the token usage and grounding calls of a Gemini response.
     *
     * Thinking and tool-use prompt tokens are reported beside the prompt and
     * candidate counts and billed too; GeminiUsage folds them in.
     *
     * @param  array<string, mixed>  $requestData
     * @param  array<string, mixed>  $responseData
     */
    public function extractMetrics(array $requestData, array $responseData): Metrics
    {
        return new Metrics(
            tokens: GeminiUsage::tokens(GeminiUsage::metadata($responseData)),
            toolCalls: GeminiUsage::groundingCalls($responseData),
        );
    }

    /**
     * Get the model from the response's `modelVersion`.
     *
     * @param  array<string, mixed>  $response
     */
    public function extractModelFromResponse(array $response): ?string
    {
        return Value::stringOrNull($response['modelVersion'] ?? null);
    }

    /**
     * Get the answer text of the first candidate, leaving out thought summaries.
     *
     * @param  array<string, mixed>  $response
     */
    public function extractResponse(array $response): ?string
    {
        $parts = Value::get($response, 'candidates', 0, 'content', 'parts');

        if (! is_array($parts)) {
            return null;
        }

        $texts = [];

        foreach ($parts as $part) {
            $text = Value::stringOrNull(Value::get($part, 'text'));

            // Thought summaries are not part of the answer.
            if (filled($text) && ! Value::get($part, 'thought')) {
                $texts[] = $text;
            }
        }

        if (blank($texts)) {
            return null;
        }

        return count($texts) === 1 ? $texts[0] : implode("\n", $texts);
    }

    /**
     * Get the first candidate's finish reason.
     *
     * @param  array<string, mixed>  $response
     */
    public function extractFinishReason(array $response): ?string
    {
        return Value::stringOrNull(Value::get($response, 'candidates', 0, 'finishReason'));
    }

    /**
     * Determine if the body is a generateContent response.
     *
     * @param  array<string, mixed>  $data
     */
    public function matchesResponse(array $data): bool
    {
        return isset($data['candidates']) || isset($data['usageMetadata']);
    }

    /**
     * Get the stream handler for a streamed generateContent response.
     */
    public function streamingHandler(): StreamHandler
    {
        return new GenerateContentStreaming;
    }
}

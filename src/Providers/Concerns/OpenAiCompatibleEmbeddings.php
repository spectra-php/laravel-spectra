<?php

declare(strict_types=1);

namespace Spectra\Providers\Concerns;

use Spectra\Data\Metrics;
use Spectra\Data\TokenMetrics;
use Spectra\Support\Payload;
use Spectra\Support\Value;

/**
 * Reads an OpenAI-style embedding list: `data[].embedding` and a `usage` with
 * `prompt_tokens` and `total_tokens`. The usage has no completion count, so
 * it is taken as `total_tokens` minus `prompt_tokens`.
 */
trait OpenAiCompatibleEmbeddings
{
    /**
     * Get the token usage of an embedding response.
     *
     * @param  array<string, mixed>  $requestData
     * @param  array<string, mixed>  $responseData
     */
    public function extractMetrics(array $requestData, array $responseData): Metrics
    {
        $promptTokens = Payload::int(Value::get($responseData, 'usage', 'prompt_tokens'));

        return new Metrics(
            tokens: new TokenMetrics(
                promptTokens: $promptTokens,
                completionTokens: max(0, Payload::int(Value::get($responseData, 'usage', 'total_tokens')) - $promptTokens),
            ),
        );
    }

    /**
     * Get a placeholder text naming the dimensions of the first embedding.
     *
     * @param  array<string, mixed>  $response
     */
    public function extractResponse(array $response): ?string
    {
        $embedding = data_get($response, 'data.0.embedding');

        // A stored response has its vectors stripped unless `store_embeddings` is on.
        if (! is_array($embedding)) {
            return null;
        }

        $dimensions = count($embedding);

        return "[embedding: {$dimensions} dimensions]";
    }

    /**
     * Determine if the body is an embedding list.
     *
     * @param  array<string, mixed>  $data
     */
    public function matchesResponse(array $data): bool
    {
        return ($data['object'] ?? null) === 'list' && Value::get($data, 'data', 0, 'embedding') !== null;
    }
}

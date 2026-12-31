<?php

declare(strict_types=1);

namespace Spectra\Providers\Perplexity\Handlers;

use Spectra\Concerns\ExtractsModelField;
use Spectra\Concerns\MatchesEndpoints;
use Spectra\Contracts\ExtractsModelFromResponse;
use Spectra\Contracts\Handler;
use Spectra\Contracts\MatchesResponseShape;
use Spectra\Data\Metrics;
use Spectra\Data\TokenMetrics;
use Spectra\Enums\ModelType;
use Spectra\Providers\Perplexity\Concerns\ReadsReportedCost;
use Spectra\Support\Payload;
use Spectra\Support\Value;

/**
 * Perplexity embeddings (`/v1/embeddings`) and the v1 contextualized
 * embeddings (`/v1/contextualizedembeddings`), billed on input tokens.
 *
 * A vector is a base64 string, not a list of floats. Pre-chunked documents
 * and split images answer with one list per input, whose `data` holds a
 * vector per chunk.
 */
class EmbeddingHandler implements ExtractsModelFromResponse, Handler, MatchesResponseShape
{
    use ExtractsModelField;
    use MatchesEndpoints;
    use ReadsReportedCost;

    /**
     * Get the model type this handler records.
     */
    public function modelType(): ModelType
    {
        return ModelType::Embedding;
    }

    /**
     * Get the embedding endpoint paths.
     */
    public function endpoints(): array
    {
        return ['/v1/embeddings', '/v1/contextualizedembeddings'];
    }

    /**
     * Get the input tokens and reported cost of an embedding response.
     *
     * @param  array<string, mixed>  $requestData
     * @param  array<string, mixed>  $responseData
     */
    public function extractMetrics(array $requestData, array $responseData): Metrics
    {
        $usage = Value::map($responseData['usage'] ?? null);

        return new Metrics(
            tokens: new TokenMetrics(
                promptTokens: Payload::int($usage['prompt_tokens'] ?? $usage['total_tokens'] ?? null),
                completionTokens: 0,
            ),
            reportedCostInCents: $this->costFromUsage($usage),
        );
    }

    /**
     * Get a placeholder text naming how many vectors came back, chunks included.
     *
     * @param  array<string, mixed>  $response
     */
    public function extractResponse(array $response): ?string
    {
        if (! is_array($response['data'] ?? null)) {
            return null;
        }

        $count = collect($response['data'])->sum(function (mixed $item): int {
            $chunks = Value::get($item, 'data');

            return is_array($chunks) ? count($chunks) : 1;
        });

        return "[embeddings: {$count}]";
    }

    /**
     * Determine if the body is an embedding list, contextualized or not.
     *
     * @param  array<string, mixed>  $data
     */
    public function matchesResponse(array $data): bool
    {
        return ($data['object'] ?? null) === 'list'
            && (Value::get($data, 'data', 0, 'embedding') !== null || Value::get($data, 'data', 0, 'data', 0, 'embedding') !== null);
    }
}

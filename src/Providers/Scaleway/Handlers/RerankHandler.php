<?php

declare(strict_types=1);

namespace Spectra\Providers\Scaleway\Handlers;

use Spectra\Concerns\ExtractsModelField;
use Spectra\Concerns\MatchesParametricEndpoints;
use Spectra\Contracts\ExtractsModelFromResponse;
use Spectra\Contracts\Handler;
use Spectra\Data\Metrics;
use Spectra\Data\SearchMetrics;
use Spectra\Data\TokenMetrics;
use Spectra\Enums\ModelType;
use Spectra\Support\Payload;
use Spectra\Support\Value;

/**
 * Scaleway reranking (`/v1/rerank`, optionally under a project id). Scaleway
 * reranks with an embedding model and bills its tokens
 * (`usage.total_tokens`) at that model's embedding price.
 */
class RerankHandler implements ExtractsModelFromResponse, Handler
{
    use ExtractsModelField;
    use MatchesParametricEndpoints;

    /**
     * Get the model type Scaleway rerank requests are recorded as.
     */
    public function modelType(): ModelType
    {
        return ModelType::Text;
    }

    /**
     * Get the Scaleway rerank paths, with or without a project id.
     */
    public function endpoints(): array
    {
        return [
            '/v1/rerank',
            '/{project_id}/v1/rerank',
        ];
    }

    /**
     * Build the billed embedding tokens and one search of a Scaleway rerank.
     *
     * @param  array<string, mixed>  $requestData
     * @param  array<string, mixed>  $responseData
     */
    public function extractMetrics(array $requestData, array $responseData): Metrics
    {
        return new Metrics(
            tokens: new TokenMetrics(
                promptTokens: Payload::int(Value::get($responseData, 'usage', 'prompt_tokens') ?? Value::get($responseData, 'usage', 'total_tokens')),
                completionTokens: 0,
            ),
            search: new SearchMetrics(count: 1),
        );
    }

    /**
     * Describe a Scaleway rerank response by its number of results.
     *
     * @param  array<string, mixed>  $response
     */
    public function extractResponse(array $response): ?string
    {
        $results = $response['data'] ?? $response['results'] ?? null;

        if (! is_array($results)) {
            return null;
        }

        $count = count($results);

        return "[rerank: {$count} results]";
    }
}

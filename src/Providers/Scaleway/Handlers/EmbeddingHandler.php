<?php

declare(strict_types=1);

namespace Spectra\Providers\Scaleway\Handlers;

use Spectra\Concerns\ExtractsModelField;
use Spectra\Concerns\MatchesParametricEndpoints;
use Spectra\Contracts\ExtractsModelFromResponse;
use Spectra\Contracts\Handler;
use Spectra\Contracts\MatchesResponseShape;
use Spectra\Enums\ModelType;
use Spectra\Providers\Concerns\OpenAiCompatibleEmbeddings;

/**
 * Scaleway embeddings (`/v1/embeddings`, optionally under a project id),
 * billed per input token.
 */
class EmbeddingHandler implements ExtractsModelFromResponse, Handler, MatchesResponseShape
{
    use ExtractsModelField;
    use MatchesParametricEndpoints;
    use OpenAiCompatibleEmbeddings;

    /**
     * Get the model type Scaleway embedding requests are recorded as.
     */
    public function modelType(): ModelType
    {
        return ModelType::Embedding;
    }

    /**
     * Get the Scaleway embeddings paths, with or without a project id.
     */
    public function endpoints(): array
    {
        return [
            '/v1/embeddings',
            '/{project_id}/v1/embeddings',
        ];
    }
}

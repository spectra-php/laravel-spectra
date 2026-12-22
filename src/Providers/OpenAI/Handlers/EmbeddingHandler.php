<?php

declare(strict_types=1);

namespace Spectra\Providers\OpenAI\Handlers;

use Spectra\Concerns\ExtractsModelField;
use Spectra\Concerns\MatchesEndpoints;
use Spectra\Contracts\ExtractsModelFromResponse;
use Spectra\Contracts\Handler;
use Spectra\Contracts\MatchesResponseShape;
use Spectra\Enums\ModelType;
use Spectra\Providers\Concerns\OpenAiCompatibleEmbeddings;

/**
 * Embeddings (`/v1/embeddings`), billed on input tokens only.
 */
class EmbeddingHandler implements ExtractsModelFromResponse, Handler, MatchesResponseShape
{
    use ExtractsModelField;
    use MatchesEndpoints;
    use OpenAiCompatibleEmbeddings;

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
        return [
            '/v1/embeddings',
        ];
    }
}

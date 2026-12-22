<?php

declare(strict_types=1);

namespace Spectra\Providers\Mistral\Handlers;

use Spectra\Concerns\ExtractsModelField;
use Spectra\Concerns\MatchesEndpoints;
use Spectra\Contracts\ExtractsModelFromResponse;
use Spectra\Contracts\Handler;
use Spectra\Contracts\MatchesResponseShape;
use Spectra\Enums\ModelType;
use Spectra\Providers\Concerns\OpenAiCompatibleEmbeddings;

/**
 * Mistral embeddings (`/v1/embeddings`), billed on input tokens only.
 */
class EmbeddingHandler implements ExtractsModelFromResponse, Handler, MatchesResponseShape
{
    use ExtractsModelField;
    use MatchesEndpoints;
    use OpenAiCompatibleEmbeddings;

    /**
     * Get the model type Mistral embedding requests are recorded as.
     */
    public function modelType(): ModelType
    {
        return ModelType::Embedding;
    }

    /**
     * Get the Mistral embeddings endpoint path.
     */
    public function endpoints(): array
    {
        return [
            '/v1/embeddings',
        ];
    }
}

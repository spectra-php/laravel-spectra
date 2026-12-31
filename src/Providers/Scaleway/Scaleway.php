<?php

declare(strict_types=1);

namespace Spectra\Providers\Scaleway;

use Spectra\Contracts\Handler;
use Spectra\Providers\Provider;
use Spectra\Providers\Scaleway\Handlers\ChatHandler;
use Spectra\Providers\Scaleway\Handlers\EmbeddingHandler;
use Spectra\Providers\Scaleway\Handlers\RerankHandler;
use Spectra\Providers\Scaleway\Handlers\TranscriptionHandler;

/**
 * Scaleway Generative APIs (serverless), an OpenAI-compatible API hosted in
 * Europe at `api.scaleway.ai`, priced in euros.
 *
 * Dedicated deployments run on their own hosts and are not tracked.
 */
class Scaleway extends Provider
{
    /**
     * Get the slug Scaleway requests are recorded under.
     */
    public function getProvider(): string
    {
        return 'scaleway';
    }

    /**
     * Get the host the Scaleway Generative APIs are served from.
     */
    public function getHosts(): array
    {
        return ['api.scaleway.ai'];
    }

    /**
     * Get the handlers for Scaleway embeddings, transcription, rerank and chat.
     *
     * @return list<Handler>
     */
    public function handlers(): array
    {
        return [
            resolve(EmbeddingHandler::class),
            resolve(TranscriptionHandler::class),
            resolve(RerankHandler::class),
            resolve(ChatHandler::class),
        ];
    }
}

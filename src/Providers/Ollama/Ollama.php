<?php

declare(strict_types=1);

namespace Spectra\Providers\Ollama;

use Spectra\Contracts\Handler;
use Spectra\Providers\Ollama\Handlers\ChatHandler;
use Spectra\Providers\Ollama\Handlers\EmbeddingHandler;
use Spectra\Providers\Provider;

/**
 * Ollama, a local model server. Requests are tracked for tokens and latency,
 * but are priced at zero since the models run on the user's own hardware.
 */
class Ollama extends Provider
{
    /**
     * Get the slug Ollama requests are recorded under.
     */
    public function getProvider(): string
    {
        return 'ollama';
    }

    /**
     * Get the local hosts an Ollama server listens on by default.
     */
    public function getHosts(): array
    {
        return ['localhost:11434', '127.0.0.1:11434'];
    }

    /**
     * Get the handlers for Ollama's native embed and chat endpoints.
     *
     * @return list<Handler>
     */
    public function handlers(): array
    {
        return [
            resolve(EmbeddingHandler::class),
            resolve(ChatHandler::class),
        ];
    }
}

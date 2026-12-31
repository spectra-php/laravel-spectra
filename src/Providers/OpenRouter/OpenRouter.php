<?php

declare(strict_types=1);

namespace Spectra\Providers\OpenRouter;

use Spectra\Contracts\Handler;
use Spectra\Contracts\ReportsRequestCost;
use Spectra\Providers\OpenRouter\Handlers\ChatHandler;
use Spectra\Providers\OpenRouter\Handlers\EmbeddingHandler;
use Spectra\Providers\OpenRouter\Handlers\ImageGenerationHandler;
use Spectra\Providers\OpenRouter\Handlers\ImageHandler;
use Spectra\Providers\OpenRouter\Handlers\RerankHandler;
use Spectra\Providers\OpenRouter\Handlers\VideoHandler;
use Spectra\Providers\Provider;

/**
 * OpenRouter: one OpenAI-compatible API in front of many model providers.
 *
 * Every response reports the cost OpenRouter charged (`usage.cost`), which
 * Spectra records as the exact cost; the pricing catalog is only a fallback
 * for responses without it.
 */
class OpenRouter extends Provider implements ReportsRequestCost
{
    /**
     * Get the provider's slug.
     */
    public function getProvider(): string
    {
        return 'openrouter';
    }

    /**
     * Get the hosts OpenRouter's API is served from.
     */
    public function getHosts(): array
    {
        return ['openrouter.ai'];
    }

    /**
     * Get the handlers for OpenRouter's endpoints, specialists after the chat handler.
     *
     * @return list<Handler>
     */
    public function handlers(): array
    {
        // ImageHandler must come after ChatHandler: both match the same
        // endpoint, and specialists are resolved from the end of this list.
        return [
            resolve(ChatHandler::class),
            resolve(ImageHandler::class),
            resolve(ImageGenerationHandler::class),
            resolve(VideoHandler::class),
            resolve(EmbeddingHandler::class),
            resolve(RerankHandler::class),
        ];
    }
}

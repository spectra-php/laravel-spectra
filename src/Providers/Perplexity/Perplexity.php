<?php

declare(strict_types=1);

namespace Spectra\Providers\Perplexity;

use Spectra\Contracts\ExtractsPricingTierFromRequest;
use Spectra\Contracts\ExtractsPricingTierFromResponse;
use Spectra\Contracts\Handler;
use Spectra\Contracts\ReportsRequestCost;
use Spectra\Enums\PricingTier;
use Spectra\Providers\Perplexity\Handlers\AgentHandler;
use Spectra\Providers\Perplexity\Handlers\BackgroundAgentHandler;
use Spectra\Providers\Perplexity\Handlers\ChatHandler;
use Spectra\Providers\Perplexity\Handlers\EmbeddingHandler;
use Spectra\Providers\Provider;

/**
 * Perplexity: the Agent API, Sonar chat completions and embeddings.
 *
 * Every tracked response reports its cost in `usage.cost.total_cost`, search
 * and tool fees included, so the pricing catalog has no Perplexity section.
 * The endpoints that answer without a cost (Orchestrator, Search, Decisions)
 * and the Context API are not tracked.
 */
class Perplexity extends Provider implements ExtractsPricingTierFromRequest, ExtractsPricingTierFromResponse, ReportsRequestCost
{
    /**
     * Get the provider's slug.
     */
    public function getProvider(): string
    {
        return 'perplexity';
    }

    /**
     * Get the host Perplexity's API is served from.
     */
    public function getHosts(): array
    {
        return ['api.perplexity.ai'];
    }

    /**
     * Get the handlers for Perplexity's endpoints.
     *
     * @return list<Handler>
     */
    public function handlers(): array
    {
        return [
            resolve(AgentHandler::class),
            resolve(BackgroundAgentHandler::class),
            resolve(ChatHandler::class),
            resolve(EmbeddingHandler::class),
        ];
    }

    /**
     * Get the pricing tier from the request's `service_tier`.
     *
     * @param  array<string, mixed>  $requestData
     */
    public function extractPricingTierFromRequest(array $requestData): ?string
    {
        return $this->tier($requestData['service_tier'] ?? null);
    }

    /**
     * Get the pricing tier from the response's `service_tier`.
     *
     * @param  array<string, mixed>  $responseData
     */
    public function extractPricingTierFromResponse(array $responseData): ?string
    {
        return $this->tier($responseData['service_tier'] ?? null);
    }

    /**
     * Map an Agent API service tier to a PricingTier value.
     */
    protected function tier(mixed $serviceTier): ?string
    {
        return match ($serviceTier) {
            'default' => PricingTier::Standard->value,
            'flex' => PricingTier::Flex->value,
            'priority' => PricingTier::Priority->value,
            default => null,
        };
    }
}

<?php

declare(strict_types=1);

namespace Spectra\Providers;

use Illuminate\Support\Arr;
use JsonException;
use Spectra\Contracts\ExtractsModelFromRequest;
use Spectra\Contracts\ExtractsModelFromResponse;
use Spectra\Contracts\Handler;
use Spectra\Contracts\HasFinishReason;
use Spectra\Contracts\MatchesResponseShape;
use Spectra\Data\Metrics;
use Spectra\Enums\ModelType;
use Spectra\Support\Value;

/**
 * Base class for an AI provider Spectra can track: built-in ones and custom
 * providers users register.
 *
 * A provider names its slug, its hosts and its handlers, plus the quirks that
 * apply across its endpoints (where the response id lives, the pricing tier,
 * an alternate path layout). Everything about one endpoint belongs to a
 * handler, so this class mostly resolves the right handler and delegates.
 */
abstract class Provider
{
    /** @var Handler[]|null */
    private ?array $cachedHandlers = null;

    /**
     * Get the provider's slug, as stored on tracked requests.
     */
    abstract public function getProvider(): string;

    /**
     * Get the hosts this provider's API is served from.
     *
     * @return array<string>
     */
    abstract public function getHosts(): array;

    /**
     * Get the handlers for this provider's endpoints, generic handlers first.
     *
     * When several handlers match the same endpoint, resolution walks this
     * list in REVERSE and picks the first whose matchesResponse() accepts the
     * body — so specialists (narrow response shapes) must come after the
     * generic handler they specialize.
     *
     * @return Handler[]
     */
    abstract public function handlers(): array;

    /**
     * Rewrite a request path into the form this provider's endpoints use.
     *
     * Lets a provider be served under another path layout (Azure OpenAI's
     * /openai/deployments/{deployment}/... for example). Called before
     * endpoint matching; the path is returned unchanged by default.
     */
    public function normalizeEndpoint(string $path): string
    {
        return $path;
    }

    /**
     * Get the deployment a request path names, before normalizeEndpoint()
     * drops it (an Azure OpenAI `/openai/deployments/{deployment}/` path),
     * or null for providers without deployments. It stands in for the model
     * when neither the response nor the request names one.
     */
    public function extractDeployment(string $path): ?string
    {
        return null;
    }

    /**
     * Get the provider's handlers, built once per instance.
     *
     * @return Handler[]
     */
    protected function resolvedHandlers(): array
    {
        return $this->cachedHandlers ??= $this->handlers();
    }

    /**
     * Aggregate endpoints from all handlers.
     *
     * @return array<string>
     */
    public function getEndpoints(): array
    {
        $endpoints = [];

        foreach ($this->resolvedHandlers() as $handler) {
            $endpoints = array_merge($endpoints, $handler->endpoints());
        }

        return $endpoints;
    }

    /**
     * Resolve the handler for an endpoint, using the response shape when several or none match.
     *
     * @param  array<string, mixed>  $responseData
     */
    public function resolveHandler(string $endpoint, array $responseData = []): ?Handler
    {
        $matches = [];

        foreach ($this->resolvedHandlers() as $handler) {
            if ($handler->matchesEndpoint($endpoint)) {
                $matches[] = $handler;
            }
        }

        // No endpoint matches: only the response shape can tell.
        if (blank($matches) && filled($responseData)) {
            return $this->matchByShape($this->resolvedHandlers(), $responseData);
        }

        if (count($matches) <= 1) {
            return $matches[0] ?? null;
        }

        $specialist = filled($responseData) ? $this->matchByShape($matches, $responseData) : null;

        // No specialist matched: fall back to the first (default) handler.
        return $specialist ?? $matches[0];
    }

    /**
     * Get the handler whose response shape the body has. Specialists are
     * listed last (see handlers()), so the later entries are asked first.
     *
     * @param  array<Handler>  $handlers
     * @param  array<string, mixed>  $responseData
     */
    private function matchByShape(array $handlers, array $responseData): ?Handler
    {
        return Arr::first(
            array_reverse($handlers),
            fn (Handler $handler): bool => $handler instanceof MatchesResponseShape && $handler->matchesResponse($responseData),
        );
    }

    /**
     * Resolve handler from endpoint, or infer from response shape via matchesResponse().
     */
    protected function resolveHandlerFor(string $endpoint, mixed $response): ?Handler
    {
        if (filled($endpoint)) {
            return $this->resolveHandler($endpoint, $this->toArray($response));
        }

        return $this->matchByShape($this->resolvedHandlers(), $this->toArray($response));
    }

    /**
     * Get the usage metrics of a response from the handler that owns it.
     *
     * @param  array<string, mixed>  $requestData
     */
    public function extractMetrics(mixed $response, string $endpoint = '', array $requestData = []): Metrics
    {
        $handler = $this->resolveHandlerFor($endpoint, $response);

        if (! $handler instanceof Handler) {
            return new Metrics;
        }

        return $handler->extractMetrics($requestData, $this->toArray($response));
    }

    /**
     * Get the response text from its handler, or the JSON-encoded body as a fallback.
     */
    public function extractResponse(mixed $response, string $endpoint = ''): ?string
    {
        $handler = $this->resolveHandlerFor($endpoint, $response);

        if ($handler instanceof Handler) {
            $result = $handler->extractResponse($this->toArray($response));

            if ($result !== null) {
                return $result;
            }
        }

        $responseData = $this->toArray($response);

        if (blank($responseData)) {
            return null;
        }

        try {
            return json_encode($responseData, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
    }

    /**
     * Get the model named in the response, when its handler reads one.
     */
    public function extractModel(mixed $response, string $endpoint = ''): ?string
    {
        $handler = $this->resolveHandlerFor($endpoint, $response);

        if ($handler instanceof ExtractsModelFromResponse) {
            return $handler->extractModelFromResponse($this->toArray($response));
        }

        return null;
    }

    /**
     * Get the response's finish reason, when its handler reads one.
     */
    public function extractFinishReason(mixed $response, string $endpoint = ''): ?string
    {
        $handler = $this->resolveHandlerFor($endpoint, $response);

        if ($handler instanceof HasFinishReason) {
            return $handler->extractFinishReason($this->toArray($response));
        }

        return null;
    }

    /**
     * Get the response id from the body's `id` key.
     */
    public function extractResponseId(mixed $response, string $endpoint = ''): ?string
    {
        $id = Value::stringOrNull($this->toArray($response)['id'] ?? null);

        return filled($id) ? $id : null;
    }

    /**
     * Extract the model name from request data and endpoint.
     *
     * Delegates to the handler if it implements ExtractsModelFromRequest,
     * otherwise falls back to $requestData['model'].
     *
     * @param  array<string, mixed>  $requestData
     */
    public function extractModelFromRequest(array $requestData, string $endpoint): ?string
    {
        $handler = $this->resolveHandler($endpoint);

        if ($handler instanceof ExtractsModelFromRequest) {
            return $handler->extractModelFromRequest($requestData, $endpoint);
        }

        $model = Value::stringOrNull($requestData['model'] ?? null);

        return filled($model) ? $model : null;
    }

    /**
     * Resolve the model type of the handler that owns the endpoint.
     *
     * @param  array<string, mixed>  $requestData
     */
    public function resolveModelType(string $endpoint, array $requestData = []): ?ModelType
    {
        return $this->resolveHandler($endpoint)?->modelType();
    }

    /**
     * Convert a response (array, SDK object or other object) to an array.
     *
     * @return array<string, mixed>
     */
    protected function toArray(mixed $response): array
    {
        if (is_array($response)) {
            return Value::map($response);
        }

        if (is_object($response)) {
            if (method_exists($response, 'toArray')) {
                return Value::map($response->toArray());
            }

            try {
                $decoded = json_decode(json_encode($response, JSON_THROW_ON_ERROR), associative: true, depth: 512, flags: JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                return [];
            }

            return Value::map($decoded);
        }

        return [];
    }
}

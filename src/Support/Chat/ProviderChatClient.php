<?php

declare(strict_types=1);

namespace Spectra\Support\Chat;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Spectra\Data\ChatResult;
use Spectra\Models\SpectraRequest;
use Spectra\Spectra;
use Spectra\Support\ApiKeyResolver;
use Spectra\Support\MessageTextExtractor;
use Spectra\Support\ProviderRegistry;
use Spectra\Support\Redaction\Redactor;
use Spectra\Support\Tracking\RecordingSwitch;
use Spectra\Support\Tracking\RequestContext;
use Spectra\Support\Value;

/**
 * Sends the chat calls Spectra makes itself, for the Playground and the
 * judges, and reads their result.
 *
 * The base URL and key come from the app's config, and the call goes through
 * `withAITracking()`, so it is recorded and priced like any other call.
 */
class ProviderChatClient
{
    /**
     * The endpoint a chat call goes to, per provider, in the order the Playground
     * lists them. A Gemini endpoint's model is filled in when the call is sent.
     *
     * @var array<string, string>
     */
    public const CHAT_ENDPOINTS = [
        'openai' => '/v1/chat/completions',
        'anthropic' => '/v1/messages',
        'google' => '/v1beta/models/model:generateContent',
        'groq' => '/openai/v1/chat/completions',
        'mistral' => '/v1/chat/completions',
        'openrouter' => '/api/v1/chat/completions',
        'xai' => '/v1/chat/completions',
        'cohere' => '/v2/chat',
        'ollama' => '/api/chat',
    ];

    /** A Gemini chat endpoint: its version, its model, and whether it streams. */
    public const GEMINI_ENDPOINT = '#^/([^/]+)/models/([^/:]+):(?:stream)?generateContent$#i';

    /** Ollama streams unless told not to, and needs no API key. */
    protected const KEYLESS_PROVIDER = 'ollama';

    /**
     * Keys whose value is a JSON object in the chat APIs. A stored body comes
     * back from the database as PHP arrays, so an empty `{}` has become `[]`,
     * which providers reject where they expect an object.
     */
    protected const OBJECT_KEYS = ['properties', 'parameters', 'input_schema', 'schema', 'metadata', 'generationConfig', 'options', 'arguments'];

    /**
     * Create a new provider chat client instance.
     */
    public function __construct(
        protected ApiKeyResolver $apiKeyResolver,
        protected ProviderRegistry $providers,
        protected MessageTextExtractor $textExtractor,
        protected Spectra $spectra,
    ) {}

    /**
     * Get the slugs of the providers a chat call can be sent to.
     *
     * @return list<string>
     */
    public function providers(): array
    {
        return array_keys(self::CHAT_ENDPOINTS);
    }

    /**
     * Determine if the provider's key is configured, or the provider needs none.
     */
    public function hasKey(string $provider): bool
    {
        return $provider === self::KEYLESS_PROVIDER || filled($this->apiKeyResolver->resolve($provider));
    }

    /**
     * Get the message to show when the provider's key isn't configured, or null when it is.
     */
    public function missingKeyReason(string $provider): ?string
    {
        if ($this->hasKey($provider)) {
            return null;
        }

        return "No API key was found for {$this->providers->displayName($provider)}. Set spectra.api_keys.{$provider} in config/spectra.php, or the service's usual config key.";
    }

    /**
     * Get the endpoint a chat call to the provider goes to.
     */
    public function chatEndpoint(string $provider): string
    {
        return self::CHAT_ENDPOINTS[$provider];
    }

    /**
     * Get the provider's base URL from the app's config, or its default host.
     * Only the scheme and host are used: configured URLs often end in the API
     * version (`https://api.openai.com/v1`), which the stored endpoint has too.
     */
    public function baseUrl(string $provider): string
    {
        $configured = $this->apiKeyResolver->resolveBaseUrl($provider);

        if (blank($configured)) {
            $scheme = $provider === self::KEYLESS_PROVIDER ? 'http' : 'https';

            return "{$scheme}://".Arr::first($this->providers->provider($provider)?->getHosts() ?? []);
        }

        // openai-php's base_uri is written without a scheme.
        $url = Str::contains($configured, '://') ? $configured : "https://{$configured}";
        $parts = parse_url($url);
        $port = isset($parts['port']) ? ":{$parts['port']}" : '';

        return ($parts['scheme'] ?? 'https').'://'.($parts['host'] ?? '').$port;
    }

    /**
     * Get the body to send: streaming and background mode off, since a reply
     * is read in one piece, and empty JSON objects restored.
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    public function prepareBody(string $provider, array $body): array
    {
        $body = Arr::except($body, ['stream', 'stream_options', 'background']);

        if ($provider === self::KEYLESS_PROVIDER) {
            $body['stream'] = false;
        }

        return Value::map($this->withEmptyObjects($body));
    }

    /**
     * Send a body to the provider's endpoint, and get the result. The caller
     * takes the endpoint from a stored call or chatEndpoint(), never from input.
     *
     * @param  array<string, mixed>  $body
     * @param  array<string, mixed>  $options  Tracking options: tags, metadata, a trace id
     * @param  int  $timeout  Seconds to wait for the provider
     */
    public function send(string $provider, string $endpoint, string $model, array $body, array $options, int $timeout): ChatResult
    {
        $endpoint = $this->endpointFor($provider, $endpoint, $model);
        $payload = $this->prepareBody($provider, $body);

        // A Gemini endpoint names the model; every other API reads it from the body.
        if ($provider === 'google') {
            unset($payload['model']);
        } else {
            $payload['model'] = $model;
        }

        $response = null;

        try {
            $response = $this->pendingRequest($provider, $model, $options, $timeout)->post($this->baseUrl($provider).$endpoint, $payload);
        } catch (ConnectionException) {
            // GuzzleMiddleware records the failure, and the context holds its message.
        }

        return $this->result($provider, $endpoint, $model, $response);
    }

    /**
     * Get the path to call: the stored endpoint, with Gemini's model in it and
     * its streaming method swapped for the plain one.
     */
    protected function endpointFor(string $provider, string $endpoint, string $model): string
    {
        if ($provider !== 'google') {
            return $endpoint;
        }

        return Str::replaceMatches(
            self::GEMINI_ENDPOINT,
            fn (array $matches): string => '/'.Value::string($matches[1]).'/models/'.rawurlencode($model).':generateContent',
            $endpoint,
        ) ?? $endpoint;
    }

    /**
     * Build the tracked HTTP request with the provider's way of sending a key.
     *
     * @param  array<string, mixed>  $options
     */
    protected function pendingRequest(string $provider, string $model, array $options, int $timeout): PendingRequest
    {
        $key = $this->apiKeyResolver->resolve($provider);

        $request = Http::withAITracking($provider, $model, $options)->acceptJson()->timeout($timeout);

        return match ($provider) {
            'anthropic' => $request->withHeaders(['x-api-key' => (string) $key, 'anthropic-version' => '2023-06-01']),
            'google' => $request->withHeaders(['x-goog-api-key' => (string) $key]),
            default => filled($key) ? $request->withToken($key) : $request,
        };
    }

    /**
     * Build the call's result from what tracking recorded for the call. Reading
     * the persister's attributes keeps the cost, latency and masked error the
     * same as on the call's own page, wherever and whether the row is stored.
     */
    protected function result(string $provider, string $endpoint, string $model, ?Response $response): ChatResult
    {
        $context = $this->spectra->getCurrentContext();
        $attributes = $context instanceof RequestContext ? $this->spectra->getPersister()->buildAttributes($context) : [];
        $decoded = $response?->json();
        $responseBody = is_array($decoded) ? Value::map($decoded) : null;
        $statusCode = $response?->status();
        $errorType = Value::stringOrNull($attributes['error_type'] ?? null);

        return new ChatResult(
            succeeded: SpectraRequest::isSuccessfulOutcome($statusCode, $errorType),
            status_code: $statusCode,
            error_type: $errorType,
            error_message: Value::stringOrNull($attributes['error_message'] ?? null) ?? $this->fallbackError($response),
            reply: $this->reply($provider, $endpoint, $responseBody),
            response: $responseBody,
            model: $model,
            finish_reason: Value::stringOrNull($attributes['finish_reason'] ?? null),
            has_tool_calls: (bool) ($attributes['has_tool_calls'] ?? false),
            prompt_tokens: Value::int($attributes['prompt_tokens'] ?? 0),
            completion_tokens: Value::int($attributes['completion_tokens'] ?? 0),
            total_cost_in_cents: Value::float($attributes['total_cost_in_cents'] ?? 0),
            latency_ms: Value::intOrNull($attributes['latency_ms'] ?? null),
            request_id: $context instanceof RequestContext && $this->isRecorded() ? $context->id : null,
        );
    }

    /**
     * Get the reply text of a response body through the provider's handler.
     *
     * @param  array<string, mixed>|null  $responseBody
     */
    protected function reply(string $provider, string $endpoint, ?array $responseBody): ?string
    {
        if ($responseBody === null) {
            return null;
        }

        $call = (new SpectraRequest)->forceFill(['provider' => $provider, 'endpoint' => $endpoint, 'response' => $responseBody]);

        return rescue(fn (): ?string => $this->textExtractor->reply($call), report: false);
    }

    /**
     * Get the error of a failed response when tracking is turned off and recorded none.
     */
    protected function fallbackError(?Response $response): ?string
    {
        if (! $response instanceof Response) {
            return 'The provider could not be reached.';
        }

        return $response->successful() ? null : resolve(Redactor::class)->scrubSecrets($response->body());
    }

    /**
     * Determine if a call is saved as a row of its own.
     */
    protected function isRecorded(): bool
    {
        return $this->spectra->isEnabled()
            && config('spectra.storage.store_requests', default: true)
            && ! RecordingSwitch::isPaused();
    }

    /**
     * Turn the empty lists under object keys back into JSON objects.
     *
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    protected function withEmptyObjects(array $data): array
    {
        foreach ($data as $key => $value) {
            if (! is_array($value)) {
                continue;
            }

            // An Anthropic tool_use block with no arguments has `input: {}`.
            $isObjectKey = in_array($key, self::OBJECT_KEYS, strict: true) || ($key === 'input' && ($data['type'] ?? null) === 'tool_use');

            $data[$key] = $value === [] && $isObjectKey ? (object) [] : $this->withEmptyObjects($value);
        }

        return $data;
    }
}

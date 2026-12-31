<?php

declare(strict_types=1);

namespace Spectra\Support\Playground;

use Illuminate\Support\Str;
use Spectra\Data\Responses\PlaygroundRunResponse;
use Spectra\Enums\ModelType;
use Spectra\Models\SpectraRequest;
use Spectra\Support\Chat\ProviderChatClient;
use Spectra\Support\ProviderRegistry;
use Spectra\Support\Value;

/**
 * Sends a chat call to a provider for the dashboard's Playground: a stored call
 * again with edits, or a new prompt.
 *
 * The endpoint always comes from the stored call or the provider's list of chat
 * endpoints, and the base URL and key from the app's config, never from the browser,
 * so a run can only reach a provider's chat API. ProviderChatClient sends the
 * call, so a run is recorded and priced like any other, and is tagged `playground`.
 */
class PlaygroundClient
{
    /** The tag on every call the Playground sends. */
    public const TAG = 'playground';

    /** The metadata key that names the call a run started from. */
    public const SOURCE_METADATA_KEY = 'playground_source';

    /** The metadata key that names the new-prompt session a run belongs to. */
    public const SESSION_METADATA_KEY = 'playground_session';

    /**
     * The chat endpoints a run can be sent to, per provider. A Gemini endpoint
     * names its model, so it is matched by ProviderChatClient::GEMINI_ENDPOINT instead.
     *
     * @var array<string, list<string>>
     */
    protected const ENDPOINTS = [
        'openai' => ['/v1/chat/completions', '/v1/responses'],
        'anthropic' => ['/v1/messages'],
        'groq' => ['/openai/v1/chat/completions', '/openai/v1/responses'],
        'xai' => ['/v1/chat/completions', '/v1/responses'],
        'mistral' => ['/v1/chat/completions'],
        'openrouter' => ['/api/v1/chat/completions'],
        'cohere' => ['/v2/chat'],
        'ollama' => ['/api/chat', '/api/generate'],
    ];

    /**
     * Create a new playground client instance.
     */
    public function __construct(
        protected ProviderChatClient $chat,
        protected ProviderRegistry $providers,
    ) {}

    /**
     * Get the body a new prompt to the provider starts from.
     *
     * @return array<string, mixed>
     */
    public function newPromptBody(string $provider): array
    {
        return match ($provider) {
            'anthropic' => ['max_tokens' => 1024, 'messages' => [['role' => 'user', 'content' => '']]],
            'google' => ['contents' => [['role' => 'user', 'parts' => [['text' => '']]]]],
            default => ['messages' => [['role' => 'user', 'content' => '']]],
        };
    }

    /**
     * Determine if a stored call can be opened in the Playground: a text call
     * to a chat endpoint, with its request body stored.
     */
    public function supports(SpectraRequest $call): bool
    {
        return $this->isChatCall($call) && filled($call->request);
    }

    /**
     * Get the reason a stored call can't be run, or null when it can.
     */
    public function unavailableReason(SpectraRequest $call): ?string
    {
        if (! $this->isChatCall($call)) {
            return "The Playground runs text calls to a provider's chat endpoint. This call went to ".($call->endpoint ?? 'an unknown endpoint').' at '.$this->providers->displayName($call->provider).'.';
        }

        if (blank($call->request)) {
            return "This call's request body wasn't stored, so there is nothing to run. Payload sampling or the storage settings left it out.";
        }

        return $this->chat->missingKeyReason($call->provider);
    }

    /**
     * Get the provider's id of the model a stored call used.
     */
    public function modelOf(SpectraRequest $call): string
    {
        $model = $call->request['model'] ?? null;

        if (is_string($model) && filled($model)) {
            return $model;
        }

        if ($call->provider === 'google' && preg_match(ProviderChatClient::GEMINI_ENDPOINT, (string) $call->endpoint, $matches) === 1) {
            return $matches[2];
        }

        return $call->snapshot ?? $call->model;
    }

    /**
     * Get the stored call a run started from, if any. A run sent from another
     * run's page names the same call, so a call's runs all point at it.
     */
    public function sourceOf(SpectraRequest $call): ?string
    {
        $source = $call->metadata[self::SOURCE_METADATA_KEY] ?? null;

        return is_string($source) && Str::isUuid($source) ? $source : null;
    }

    /**
     * Get the new-prompt session a stored call belongs to, if any.
     */
    public function sessionOf(SpectraRequest $call): ?string
    {
        $session = $call->metadata[self::SESSION_METADATA_KEY] ?? null;

        return is_string($session) ? $session : null;
    }

    /**
     * Send a body to the provider's endpoint, and get the result. `$sourceId` is
     * the stored call the run started from, if any, and `$sessionId` the new-prompt
     * session it belongs to. The caller takes the endpoint from the stored call or
     * ProviderChatClient::chatEndpoint(), never from the input.
     *
     * @param  array<string, mixed>  $body
     */
    public function run(string $provider, string $endpoint, string $model, array $body, ?string $sourceId = null, ?string $sessionId = null): PlaygroundRunResponse
    {
        return PlaygroundRunResponse::fromResult($this->chat->send($provider, $endpoint, $model, $body, [
            'tags' => [self::TAG],
            'metadata' => array_filter([self::SOURCE_METADATA_KEY => $sourceId, self::SESSION_METADATA_KEY => $sessionId]),
        ], Value::int(config('spectra.dashboard.playground.timeout', 120))));
    }

    /**
     * Determine if a stored call is a text call to a chat endpoint. A call that
     * failed before its handler ran has no model type, and those are the calls
     * most worth trying again, so only another type rules a call out.
     */
    protected function isChatCall(SpectraRequest $call): bool
    {
        return in_array($call->model_type, [ModelType::Text->value, null], strict: true)
            && $this->supportsEndpoint($call->provider, (string) $call->endpoint);
    }

    /**
     * Determine if an endpoint is a chat endpoint of the provider.
     */
    protected function supportsEndpoint(string $provider, string $endpoint): bool
    {
        if ($provider === 'google') {
            return preg_match(ProviderChatClient::GEMINI_ENDPOINT, $endpoint) === 1;
        }

        return in_array($endpoint, self::ENDPOINTS[$provider] ?? [], strict: true);
    }
}

<?php

declare(strict_types=1);

namespace Spectra\Support\Tracking;

use Carbon\CarbonInterface;
use Illuminate\Support\Str;
use Spectra\Contracts\ExtractsCostMultiplier;
use Spectra\Contracts\ExtractsCostMultiplierForModel;
use Spectra\Contracts\ExtractsPricingTierFromResponse;
use Spectra\Contracts\Handler;
use Spectra\Contracts\HasExpiration;
use Spectra\Contracts\HasMedia;
use Spectra\Contracts\HasProviderLatency;
use Spectra\Contracts\ReportsJobFailure;
use Spectra\Contracts\ReturnsBinaryResponse;
use Spectra\Contracts\SkipsResponse;
use Spectra\Data\AudioMetrics;
use Spectra\Data\DocumentMetrics;
use Spectra\Data\ImageMetrics;
use Spectra\Data\Metrics;
use Spectra\Data\SearchMetrics;
use Spectra\Data\TokenMetrics;
use Spectra\Data\VideoMetrics;
use Spectra\Enums\ModelType;
use Spectra\Providers\Provider;
use Spectra\Support\AudioDurationExtractor;
use Spectra\Support\Payload;
use Spectra\Support\Pricing\PricingLookup;
use Spectra\Support\ProviderRegistry;
use Spectra\Support\Value;

/**
 * Turns a provider's response body into the fields of a tracked request.
 *
 * Every tracking path (watchers, Guzzle middleware, `Spectra::track()`,
 * streams with a final response) hands the decoded body here, so handler
 * resolution, metrics, model, tier, media and tool-call detection happen in
 * one place. Provider JSON changes without notice, so each step is guarded
 * on its own: a field it cannot read is reported and dropped, and the
 * request is still recorded with its cost.
 */
class ResponseProcessor
{
    /** Responses API output item types that are a tool call, the model's own or a built-in one. */
    public const TOOL_CALL_TYPES = [
        'function_call',
        'custom_tool_call',
        'web_search_call',
        'file_search_call',
        'code_interpreter_call',
        'computer_call',
        'mcp_call',
        'mcp_list_tools',
        'mcp_approval_request',
        'image_generation_call',
        'local_shell_call',
        'shell_call',
        'apply_patch_call',
        'tool_search_call',
        'x_search_call',
    ];

    /** Finish reasons that say the model stopped to call a tool (OpenAI, Anthropic). */
    public const TOOL_CALL_FINISH_REASONS = ['tool_calls', 'tool_use'];

    /**
     * Process a mixed (object or array) response, normalizing to array first.
     *
     * Returns [responseBody, usage] on success, or null if the response should be skipped.
     *
     * @return array{0: array<string, mixed>, 1: array<string, int|null>|TokenMetrics|null}|null
     */
    public function processResponse(RequestContext $context, mixed $response): ?array
    {
        return $this->process($context, $this->toArray($response));
    }

    /**
     * Process a successful AI response, populating the context with extracted data.
     *
     * Idempotent — skips processing if the context has already been processed.
     *
     * Returns [responseBody, usage] on success, or null if the response should be skipped.
     *
     * @param  array<string, mixed>  $body
     * @return array{0: array<string, mixed>, 1: array<string, int|null>|TokenMetrics|null}|null
     */
    public function process(RequestContext $context, array $body): ?array
    {
        if ($context->processed) {
            return [$body, $this->extractUsageFallback($body)];
        }

        $providerInstance = resolve(ProviderRegistry::class)->provider($context->provider);
        $endpoint = $context->endpoint ?? '';

        // Every step below reads provider JSON that can change shape without
        // notice. A field of the wrong type is read as missing, and each step
        // runs under its own rescue(), so one that still fails is reported
        // and left empty while the request is recorded.
        $handler = rescue(fn () => $providerInstance?->resolveHandler($endpoint, $body));

        if ($handler instanceof SkipsResponse && rescue(fn (): bool => $handler->shouldSkipResponse($body), rescue: false)) {
            return null;
        }

        $this->resolveModel($context, $providerInstance, $body, $endpoint);
        $this->resolvePricing($context, $providerInstance, $body);

        $metrics = rescue(fn () => $providerInstance?->extractMetrics($body, $endpoint, $context->requestData));
        $usage = $metrics->tokens ?? $this->extractUsageFallback($body);
        $finishReason = rescue(fn () => $providerInstance?->extractFinishReason($body, $endpoint));

        $context->finishReason = $finishReason ?? $context->finishReason;

        $this->recordToolCalls($context, $body, $metrics, $finishReason);
        $this->applyMetrics($context, $metrics);
        $this->applyHandlerDetails($context, $handler, $body);
        $this->storeMedia($context, $handler, $body);

        $context->modelType ??= $handler?->modelType()->value
            ?? rescue(fn (): ?string => $this->resolveModelType($providerInstance, $context)?->value);

        $this->resolveResponseDetails($context, $providerInstance, $body, $endpoint);

        $context->processed = true;

        $body = rescue(fn (): array => $this->stripBinaryData($body), $body);

        return [
            array_merge($body, ['finish_reason' => $finishReason]),
            $usage,
        ];
    }

    /**
     * Take the model from the response; when it differs from the requested
     * one it is the snapshot. Binary responses (TTS) and Whisper name the
     * model only in the request, so fall back to the request data.
     *
     * @param  array<string, mixed>  $body
     */
    protected function resolveModel(RequestContext $context, ?Provider $providerInstance, array $body, string $endpoint): void
    {
        rescue(function () use ($context, $providerInstance, $body, $endpoint): void {
            $responseModel = $providerInstance?->extractModel($body, $endpoint) ?? data_get($body, 'model');

            // A model that isn't a string is read as missing.
            if (is_string($responseModel) && filled($responseModel) && $responseModel !== $context->model) {
                if ($context->model === 'unknown') {
                    $context->model = $responseModel;
                } else {
                    $context->snapshot = $responseModel;
                }
            }
        });

        if ($context->model !== 'unknown') {
            return;
        }

        rescue(function () use ($context, $providerInstance, $endpoint): void {
            $requestModel = $providerInstance?->extractModelFromRequest($context->requestData, $endpoint)
                ?? $context->requestData['model']
                ?? null;

            if (is_string($requestModel) && filled($requestModel)) {
                $context->model = $requestModel;
            }
        });

        // An Azure image or speech call names its model nowhere but in the
        // deployment it went to.
        if ($context->model === 'unknown' && filled($context->deployment)) {
            $context->model = $context->deployment;
        }
    }

    /**
     * Set the pricing tier and the provider's cost multiplier. The tier the
     * provider says it served wins over what the request asked for (a
     * priority request can be downgraded, a project can default to flex);
     * an explicitly set tier wins over both.
     *
     * @param  array<string, mixed>  $body
     */
    protected function resolvePricing(RequestContext $context, ?Provider $providerInstance, array $body): void
    {
        if ($context->pricingTier === null) {
            rescue(function () use ($context, $providerInstance, $body): void {
                $responseTier = $providerInstance instanceof ExtractsPricingTierFromResponse
                    ? $providerInstance->extractPricingTierFromResponse($body)
                    : null;

                $tier = $responseTier ?? $context->requestedPricingTier;

                if ($tier !== null) {
                    $context->withPricingTier($tier);
                }
            });
        }

        if ($providerInstance instanceof ExtractsCostMultiplier) {
            $context->costMultiplier = rescue(fn (): ?float => $providerInstance->extractCostMultiplier($body, $context->requestData)) ?? $context->costMultiplier;
        }

        if ($providerInstance instanceof ExtractsCostMultiplierForModel) {
            $context->costMultiplier = rescue(fn (): ?float => $providerInstance->extractCostMultiplierForModel($context->model, $body, $context->requestData)) ?? $context->costMultiplier;
        }
    }

    /**
     * Count tool calls from the body and the handler's metrics (the higher
     * count per type wins); without any, a tool-call finish reason still
     * marks the request.
     *
     * @param  array<string, mixed>  $body
     */
    protected function recordToolCalls(RequestContext $context, array $body, ?Metrics $metrics, ?string $finishReason): void
    {
        $toolCallCounts = rescue(fn (): array => $this->countToolCalls($body), []);

        foreach ($metrics->toolCalls ?? [] as $type => $count) {
            if ($count > 0) {
                $toolCallCounts[$type] = max($toolCallCounts[$type] ?? 0, $count);
            }
        }

        if (filled($toolCallCounts)) {
            $context->hasToolCalls = true;
            $context->toolCallCounts = $toolCallCounts;
        } elseif (! $context->hasToolCalls) {
            $context->hasToolCalls = $this->detectToolCallsFromFinishReason($finishReason);
        }
    }

    /** Copy the per-unit usage (images, pages, audio, video, searches) and any reported cost. */
    protected function applyMetrics(RequestContext $context, ?Metrics $metrics): void
    {
        if (! $metrics instanceof Metrics) {
            return;
        }

        if ($metrics->reportedCostInCents !== null) {
            $context->reportedCostInCents = $metrics->reportedCostInCents;
        }

        if ($metrics->image instanceof ImageMetrics) {
            $context->imageCount = $metrics->image->count;
            $context->megapixels = $metrics->image->megapixels ?? $context->megapixels;
        }

        if ($metrics->document instanceof DocumentMetrics) {
            $context->pageCount = $metrics->document->pages;
        }

        if ($metrics->audio instanceof AudioMetrics) {
            $context->durationSeconds = $metrics->audio->durationSeconds ?? $context->durationSeconds;
            $context->inputCharacters = $metrics->audio->inputCharacters ?? $context->inputCharacters;
        }

        if ($metrics->video instanceof VideoMetrics) {
            $context->videoCount = $metrics->video->count;
            $context->durationSeconds = $metrics->video->durationSeconds ?? $context->durationSeconds;
        }

        if ($metrics->search instanceof SearchMetrics) {
            $context->searchCount = $metrics->search->count;
        }
    }

    /**
     * Read what the handler's optional contracts provide: a binary TTS
     * response's duration (getID3, if installed), expiry, provider latency
     * and an async job's failure.
     *
     * @param  array<string, mixed>  $body
     */
    protected function applyHandlerDetails(RequestContext $context, ?Handler $handler, array $body): void
    {
        // Runs before media storage, which clears rawResponseBody.
        if ($handler instanceof ReturnsBinaryResponse
            && $context->durationSeconds === null
            && $context->rawResponseBody !== null
            && $handler->modelType() === ModelType::Tts
        ) {
            $rawResponseBody = $context->rawResponseBody;
            $context->durationSeconds = rescue(fn () => resolve(AudioDurationExtractor::class)->extract($rawResponseBody));
        }

        if ($handler instanceof HasExpiration) {
            $context->expiresAt = rescue(fn (): ?CarbonInterface => $handler->extractExpiresAt($body));
        }

        if ($handler instanceof HasProviderLatency) {
            $context->providerLatencyMs = rescue(fn (): ?int => $handler->extractProviderLatency($body));
        }

        if ($handler instanceof ReportsJobFailure && ($failure = rescue(fn (): ?string => $handler->extractFailure($body))) !== null) {
            $context->errorType = ProviderErrorException::class;
            $context->errorMessage = $failure;
        }
    }

    /**
     * Store generated media when the config allows it, then drop the raw
     * body so it is never persisted.
     *
     * @param  array<string, mixed>  $body
     */
    protected function storeMedia(RequestContext $context, ?Handler $handler, array $body): void
    {
        if (! $handler instanceof HasMedia || ! config('spectra.storage.media.enabled')) {
            return;
        }

        // A paused recording stores no row, so the files would be orphans.
        if (RecordingSwitch::isPaused()) {
            $context->rawResponseBody = null;

            return;
        }

        $mediaBody = $body;
        if (filled($context->requestData)) {
            $mediaBody = array_merge($mediaBody, ['_request_data' => $context->requestData]);
        }

        $rawResponseBody = $context->rawResponseBody;
        $media = rescue(fn (): array => $handler->storeMedia($context->id, $mediaBody, $rawResponseBody), []);
        if (filled($media)) {
            $context->mediaStoragePath = $media;
        }

        $context->rawResponseBody = null;
    }

    /**
     * Fill the response id and reasoning effort when nothing set them, and
     * mark reasoning from the effort or reasoning output blocks (even when
     * reasoning_tokens is 0).
     *
     * @param  array<string, mixed>  $body
     */
    protected function resolveResponseDetails(RequestContext $context, ?Provider $providerInstance, array $body, string $endpoint): void
    {
        if ($context->responseId === null) {
            rescue(function () use ($context, $providerInstance, $body, $endpoint): void {
                $context->responseId = $providerInstance?->extractResponseId($body, $endpoint);
            });
        }

        $context->reasoningEffort ??= rescue(fn (): ?string => $this->extractReasoningEffort($context->requestData, $body));

        if (! $context->isReasoning) {
            $context->isReasoning = $context->reasoningEffort !== null
                || rescue(fn (): bool => $this->hasReasoningOutput($body), rescue: false);
        }
    }

    /**
     * Count the tool calls in a response body by type, for the per-call tool surcharge.
     *
     * Returns an associative array of tool call type => count, empty when
     * no tool calls are found.
     *
     * Supported output item types:
     * - function_call: User-defined function/tool calls (OpenAI Responses API)
     * - tool_calls: User-defined tool calls (OpenAI Completions API, counted individually)
     * - tool_use: User-defined tool calls (Anthropic)
     * - web_search_call: Built-in web search (OpenAI deep research)
     * - file_search_call: Built-in file search (OpenAI assistants)
     * - code_interpreter_call: Built-in code interpreter (OpenAI deep research)
     * - computer_call: Built-in computer use (Anthropic/OpenAI)
     * - mcp_call / mcp_list_tools: MCP tool calls (OpenAI)
     * - custom_tool_call, shell_call, apply_patch_call, tool_search_call: other built-in tools (OpenAI)
     * - x_search_call: X search (xAI Responses API)
     * - image_generation_call: Built-in image generation (OpenAI)
     * - local_shell_call: Local shell tool calls (OpenAI)
     * - mcp_approval_request: MCP approval requests (OpenAI)
     * - functionCall: Google Gemini function calls
     *
     * @param  array<string, mixed>  $body
     * @return array<string, int>
     */
    protected function countToolCalls(array $body): array
    {
        $counts = [];

        // OpenAI Completions API: choices[*].message.tool_calls
        if (is_array($body['choices'] ?? null)) {
            foreach ($body['choices'] as $choice) {
                $toolCalls = Value::get($choice, 'message', 'tool_calls');

                if (filled($toolCalls) && is_array($toolCalls)) {
                    foreach ($toolCalls as $toolCall) {
                        $type = Value::string(Value::get($toolCall, 'type'), 'function');
                        $counts[$type] = ($counts[$type] ?? 0) + 1;
                    }
                }
            }
        }

        // OpenAI Responses API: output[*].type — counts all output item types
        if (is_array($body['output'] ?? null)) {
            $containers = [];

            foreach ($body['output'] as $item) {
                $type = is_array($item) ? ($item['type'] ?? null) : null;

                if (! is_string($type) || ! $this->isToolCallType($type)) {
                    continue;
                }

                // Code interpreter is billed per container session, not per call.
                if ($type === 'code_interpreter_call' && isset($item['container_id']) && is_string($item['container_id'])) {
                    $containers[$item['container_id']] = true;

                    continue;
                }

                $counts[$type] = ($counts[$type] ?? 0) + 1;
            }

            if ($containers !== []) {
                $counts['code_interpreter_call'] = ($counts['code_interpreter_call'] ?? 0) + count($containers);
            }
        }

        // Anthropic: content[*].type === 'tool_use'
        if (is_array($body['content'] ?? null)) {
            foreach ($body['content'] as $block) {
                if (Value::get($block, 'type') === 'tool_use') {
                    $counts['tool_use'] = ($counts['tool_use'] ?? 0) + 1;
                }
            }
        }

        // Google: candidates[*].content.parts[*].functionCall
        if (is_array($body['candidates'] ?? null)) {
            foreach ($body['candidates'] as $candidate) {
                foreach (Value::array(Value::get($candidate, 'content', 'parts')) as $part) {
                    if (Value::get($part, 'functionCall') !== null) {
                        $counts['function_call'] = ($counts['function_call'] ?? 0) + 1;
                    }
                }
            }
        }

        return $counts;
    }

    /**
     * Check if an output item type represents a tool call.
     */
    protected function isToolCallType(string $type): bool
    {
        return in_array($type, self::TOOL_CALL_TYPES, strict: true);
    }

    /**
     * Detect tool calls from finish_reason when response body parsing didn't find any.
     */
    protected function detectToolCallsFromFinishReason(?string $finishReason): bool
    {
        return in_array($finishReason, self::TOOL_CALL_FINISH_REASONS, strict: true);
    }

    /**
     * Determine if a response body holds reasoning or thinking output.
     *
     * OpenAI Responses API includes output items with type "reasoning"
     * even when reasoning_tokens is reported as 0 in usage.
     *
     * @param  array<string, mixed>  $body
     */
    protected function hasReasoningOutput(array $body): bool
    {
        // OpenAI Responses API: output[*].type === 'reasoning'
        if (is_array($body['output'] ?? null)) {
            foreach ($body['output'] as $item) {
                if (Value::get($item, 'type') === 'reasoning') {
                    return true;
                }
            }
        }

        // Anthropic: content[*].type === 'thinking'
        if (is_array($body['content'] ?? null)) {
            foreach ($body['content'] as $block) {
                if (Value::get($block, 'type') === 'thinking') {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Extract the reasoning effort or thinking budget a request asked for, in each provider's format.
     *
     * Checks request data first (explicit user configuration), then falls back
     * to the response body (echoed by the Responses API).
     *
     * Supports provider-specific formats:
     * - OpenAI/xAI/Groq Chat Completions: reasoning_effort (low, medium, high)
     * - OpenAI/xAI/Groq/OpenRouter Responses API: reasoning.effort (request or response)
     * - OpenRouter: reasoning.max_tokens (token budget)
     * - Anthropic: thinking.budget_tokens (token budget)
     * - Cohere: thinking.token_budget (token budget)
     * - Google: generationConfig.thinkingConfig.thinkingBudget
     * - Ollama: think (boolean or effort string)
     * - Mistral: prompt_mode ("reasoning")
     *
     * @param  array<string, mixed>  $requestData
     * @param  array<string, mixed>  $responseData
     */
    protected function extractReasoningEffort(array $requestData, array $responseData = []): ?string
    {
        // OpenAI/xAI/Groq Chat Completions: { "reasoning_effort": "high" }
        if (isset($requestData['reasoning_effort'])) {
            return Value::stringOrNull($requestData['reasoning_effort']);
        }

        // OpenAI/xAI/Groq/OpenRouter Responses API: { "reasoning": { "effort": "high" } }
        if (($effort = Value::get($requestData, 'reasoning', 'effort')) !== null) {
            return Value::stringOrNull($effort);
        }

        // OpenRouter: { "reasoning": { "max_tokens": 2000 } }
        if (($budget = Value::get($requestData, 'reasoning', 'max_tokens')) !== null) {
            return Value::stringOrNull($budget);
        }

        // Anthropic: { "thinking": { "type": "enabled", "budget_tokens": 10000 } }
        if (($budget = Value::get($requestData, 'thinking', 'budget_tokens')) !== null) {
            return Value::stringOrNull($budget);
        }

        // Cohere: { "thinking": { "type": "enabled", "token_budget": 5000 } }
        if (($budget = Value::get($requestData, 'thinking', 'token_budget')) !== null) {
            return Value::stringOrNull($budget);
        }

        // Google: { "generationConfig": { "thinkingConfig": { "thinkingBudget": 8192 } } }
        if (($budget = Value::get($requestData, 'generationConfig', 'thinkingConfig', 'thinkingBudget')) !== null) {
            return Value::stringOrNull($budget);
        }

        // Ollama: { "think": true } or { "think": "high" }
        if (isset($requestData['think']) && $requestData['think'] !== false) {
            return is_string($requestData['think']) ? $requestData['think'] : 'enabled';
        }

        // Mistral: { "prompt_mode": "reasoning" }
        if (isset($requestData['prompt_mode']) && $requestData['prompt_mode'] === 'reasoning') {
            return 'enabled';
        }

        // Fallback: Responses API echoes reasoning config in the response body
        // e.g. { "reasoning": { "effort": "medium", "summary": null } }
        if (($effort = Value::get($responseData, 'reasoning', 'effort')) !== null) {
            return Value::stringOrNull($effort);
        }

        return null;
    }

    /**
     * Extract token usage from common usage keys when no handler reads the body.
     *
     * @param  array<string, mixed>  $body
     * @return array<string, int|null>
     */
    protected function extractUsageFallback(array $body): array
    {
        return Payload::usage($body['usage'] ?? null);
    }

    /**
     * Convert a response from an array, an SDK object or a plain object to an array.
     *
     * @return array<string, mixed>
     */
    protected function toArray(mixed $response): array
    {
        return Payload::toArray($response);
    }

    /**
     * Resolve the model type from the provider's handler, then from the pricing catalog.
     */
    protected function resolveModelType(
        ?Provider $providerInstance,
        RequestContext $context
    ): ?ModelType {
        $modelType = $providerInstance?->resolveModelType(
            $context->endpoint ?? '',
            $context->requestData
        );

        if ($modelType instanceof ModelType) {
            return $modelType;
        }

        $modelData = resolve(PricingLookup::class)->getModelData($context->provider, $context->model);

        if ($modelData) {
            $modelType = ModelType::fromPricingType($modelData['type']);

            if (! $modelType instanceof ModelType && $modelData['type'] === 'audio') {
                $modelType = $this->resolveAudioModelType($modelData, $context->model);
            }

            return $modelType;
        }

        return null;
    }

    /**
     * Resolve whether an audio model is text-to-speech or speech-to-text from its capabilities.
     *
     * @param  array{can_generate_audio: bool, can_generate_text: bool}  $modelData
     */
    protected function resolveAudioModelType(array $modelData, string $modelSlug): ModelType
    {
        $canAudio = $modelData['can_generate_audio'];
        $canText = $modelData['can_generate_text'];

        if ($canAudio && ! $canText) {
            return ModelType::Tts;
        }

        if ($canText && ! $canAudio) {
            return ModelType::Stt;
        }

        return ModelType::fromAudioSlug($modelSlug);
    }

    /**
     * Replace base64 images and audio in a response body before it is stored.
     *
     * Inline image/audio data becomes a lightweight placeholder so the
     * response column stays small. Media files are persisted separately via
     * the HasMedia contract when media storage is enabled.
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    protected function stripBinaryData(array $body): array
    {
        // OpenAI DALL-E: data[].b64_json
        if (is_array($body['data'] ?? null)) {
            foreach ($body['data'] as $i => $item) {
                if (is_array($item) && isset($item['b64_json'])) {
                    $item['b64_json'] = RequestDataFilter::STRIPPED;
                    $body['data'][$i] = $item;
                }
            }
        }

        // OpenAI Responses API: output[].result (image_generation_call base64)
        if (is_array($body['output'] ?? null)) {
            foreach ($body['output'] as $i => $item) {
                if (is_array($item) && ($item['type'] ?? null) === 'image_generation_call' && isset($item['result']) && is_string($item['result']) && strlen($item['result']) > 1000) {
                    $item['result'] = RequestDataFilter::STRIPPED;
                    $body['output'][$i] = $item;
                }
            }
        }

        // Google Gemini: candidates[].content.parts[].inlineData.data (images/audio)
        if (is_array($body['candidates'] ?? null)) {
            foreach ($body['candidates'] as $candidateIndex => $candidate) {
                if (! is_array($candidate) || ! is_array($candidate['content'] ?? null) || ! is_array($candidate['content']['parts'] ?? null)) {
                    continue;
                }

                foreach ($candidate['content']['parts'] as $partIndex => $part) {
                    if (is_array($part) && is_array($part['inlineData'] ?? null) && isset($part['inlineData']['data'])) {
                        $part['inlineData']['data'] = RequestDataFilter::STRIPPED;
                        $candidate['content']['parts'][$partIndex] = $part;
                    }
                }

                $body['candidates'][$candidateIndex] = $candidate;
            }
        }

        // Google Imagen: generatedImages[].image.imageBytes
        if (is_array($body['generatedImages'] ?? null)) {
            foreach ($body['generatedImages'] as $i => $image) {
                if (is_array($image) && is_array($image['image'] ?? null) && isset($image['image']['imageBytes'])) {
                    $image['image']['imageBytes'] = RequestDataFilter::STRIPPED;
                    $body['generatedImages'][$i] = $image;
                }
            }
        }

        // Mistral TTS: audio_data (base64 audio)
        if (isset($body['audio_data']) && is_string($body['audio_data']) && strlen($body['audio_data']) > 1000) {
            $body['audio_data'] = RequestDataFilter::STRIPPED;
        }

        // OpenRouter image generation: choices[].message.images[].image_url.url (base64 data URLs)
        if (is_array($body['choices'] ?? null)) {
            foreach ($body['choices'] as $choiceIndex => $choice) {
                if (! is_array($choice) || ! is_array($choice['message'] ?? null) || ! is_array($choice['message']['images'] ?? null)) {
                    continue;
                }

                foreach ($choice['message']['images'] as $imageIndex => $image) {
                    $url = Value::get($image, 'image_url', 'url');
                    if (is_array($image) && is_array($image['image_url'] ?? null) && is_string($url) && Str::startsWith($url, 'data:') && strlen($url) > 1000) {
                        $image['image_url']['url'] = RequestDataFilter::STRIPPED;
                        $choice['message']['images'][$imageIndex] = $image;
                    }
                }

                $body['choices'][$choiceIndex] = $choice;
            }
        }

        return $body;
    }
}

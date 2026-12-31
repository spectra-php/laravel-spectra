<?php

declare(strict_types=1);

namespace Spectra\Support\Tracking;

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use JsonException;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Spectra\Concerns\ParsesRequestData;
use Spectra\Contracts\ExtractsPricingTierFromRequest;
use Spectra\Contracts\ReturnsBinaryResponse;
use Spectra\Contracts\SkipsResponse;
use Spectra\Providers\Provider;
use Spectra\Spectra;
use Spectra\Support\ProviderRegistry;
use Spectra\Support\Value;
use Throwable;

/**
 * Guzzle middleware that tracks AI requests.
 *
 * This is the one tracking path for every HTTP route into a provider:
 * Laravel's HTTP client (registered as global middleware by HttpWatcher),
 * the openai-php client (OpenAiWatcher), the tracked handler stacks
 * (GuzzleWatcher), and the `withAITracking()` macro.
 *
 * Rules it keeps:
 * - It never reads a body the application hasn't read yet unless the body
 *   can be rewound. Streamed and one-pass bodies are wrapped in a
 *   TrackedStream and recorded once the application has read them.
 * - Tracking errors are reported, never thrown into the application.
 *
 * Usage with your own Guzzle client:
 * ```php
 * $stack = HandlerStack::create();
 * $stack->push(GuzzleMiddleware::create('openai'));
 * $client = new Client(['handler' => $stack]);
 * ```
 */
class GuzzleMiddleware
{
    use ParsesRequestData;

    /** Request option that turns tracking off for one request (`Http::withoutAITracking()`). */
    public const OPTION_DISABLED = 'spectra_disabled';

    /** Request option set by `withAITracking()` so the global middleware leaves the request to it. */
    public const OPTION_MANUAL = 'spectra_manual';

    /** Legacy opt-out header, still honoured. */
    public const MANUAL_TRACKING_HEADER = 'X-Spectra-Manual-Tracking';

    /**
     * Create a new tracking middleware instance.
     *
     * @param  string  $provider  A provider slug, or 'auto' to detect it from the host.
     * @param  array<string, mixed>  $options  Passed to Spectra::startRequest() (tags, metadata, pricing_tier, ...).
     * @param  bool  $manual  True for the `withAITracking()` macro: tracks any endpoint of the given provider.
     */
    public function __construct(
        protected string $provider,
        protected string $defaultModel = 'unknown',
        protected array $options = [],
        protected bool $manual = false,
    ) {}

    /**
     * Create the Guzzle middleware callable for a provider, or 'auto' to detect it from the host.
     *
     * @param  array<string, mixed>  $options
     */
    public static function create(
        string $provider,
        string $defaultModel = 'unknown',
        array $options = [],
        bool $manual = false,
    ): callable {
        $middleware = new self($provider, $defaultModel, $options, $manual);

        return fn (callable $handler): \Closure => fn (RequestInterface $request, array $requestOptions): PromiseInterface => $middleware($handler, $request, Value::map($requestOptions));
    }

    /**
     * Create the middleware that detects the provider from the request host.
     */
    public static function auto(): callable
    {
        return self::create('auto');
    }

    /**
     * Track the AI request through the handler, never letting a tracking failure reach the app.
     *
     * @param  callable(RequestInterface, array<string, mixed>): PromiseInterface  $handler
     * @param  array<string, mixed>  $options
     */
    public function __invoke(callable $handler, RequestInterface $request, array $options): PromiseInterface
    {
        $context = $this->safely(fn (): ?RequestContext => $this->start($request, $options));

        if (! $context instanceof RequestContext) {
            return $handler($request, $options);
        }

        try {
            $promise = $handler($request, $options);
        } catch (Throwable $throwable) {
            // Some handlers (and HTTP fakes) throw instead of rejecting.
            $this->safely(fn () => $this->onException($context, $throwable));

            throw $throwable;
        }

        return $promise->then(
            fn (ResponseInterface $response): mixed => $this->safely(fn (): ResponseInterface => $this->onResponse($context, $response)) ?? $response,
            function (Throwable $throwable) use ($context): void {
                $this->safely(fn () => $this->onException($context, $throwable));

                throw $throwable;
            }
        );
    }

    /**
     * Start tracking a request to a trackable provider endpoint, or return null to skip it.
     *
     * @param  array<string, mixed>  $options
     */
    protected function start(RequestInterface $request, array $options): ?RequestContext
    {
        $manager = resolve(Spectra::class);

        if (! $manager->isEnabled() || ($options[self::OPTION_DISABLED] ?? false)) {
            return null;
        }

        // Requests handed to withAITracking() are tracked by its own middleware.
        if (! $this->manual && (($options[self::OPTION_MANUAL] ?? false) || $request->hasHeader(self::MANUAL_TRACKING_HEADER))) {
            return null;
        }

        $registry = resolve(ProviderRegistry::class);
        $provider = $this->resolveProvider($request, $registry);

        if ($provider === null) {
            return null;
        }

        $providerInstance = $registry->provider($provider);
        $requestPath = $request->getUri()->getPath();
        $path = $providerInstance?->normalizeEndpoint($requestPath) ?? $requestPath;

        if (! $this->manual && ! $registry->isTrackableEndpoint($provider, $path)) {
            return null;
        }

        $requestData = [...$this->queryOptions($request), ...self::parsePsrRequestData($request)];

        $model = $providerInstance?->extractModelFromRequest($requestData, $path)
            ?? (is_string($requestData['model'] ?? null) ? $requestData['model'] : null)
            ?? $this->defaultModel;

        $context = $manager->startRequest($provider, $model, array_merge([
            'endpoint' => $path,
            'operation' => $request->getMethod(),
        ], $this->options));

        $context->requestData = $requestData;
        $context->endpoint = $path;
        $context->deployment = $providerInstance?->extractDeployment($requestPath);

        if ($providerInstance instanceof ExtractsPricingTierFromRequest) {
            $context->requestedPricingTier = $providerInstance->extractPricingTierFromRequest($requestData);
        }

        return $context;
    }

    /**
     * Get the options a provider takes in the query string instead of the
     * body: ElevenLabs' `output_format`. Named one by one, because a query
     * can also carry a key (Google's `?key=`), which must never be stored.
     *
     * @return array<string, string>
     */
    protected function queryOptions(RequestInterface $request): array
    {
        parse_str($request->getUri()->getQuery(), $query);

        $options = [];

        foreach (['output_format'] as $name) {
            $value = $query[$name] ?? null;

            if (is_string($value)) {
                $options[$name] = $value;
            }
        }

        return $options;
    }

    /**
     * Record the provider's response, wrapping streamed bodies so they are tracked as they are read.
     */
    protected function onResponse(RequestContext $context, ResponseInterface $response): ResponseInterface
    {
        $context->httpStatus = $response->getStatusCode();

        if ($response->getStatusCode() >= 400) {
            return $this->withBody($context, $response, fn (string $body) => $this->recordHttpError($context, $response->getStatusCode(), $body));
        }

        if (StreamDetector::isStreamingResponse($response, $context->provider, $context->endpoint, $context->requestData)) {
            return $this->trackStream($context, $response);
        }

        return $this->withBody($context, $response, fn (string $body) => $this->recordBody($context, $body));
    }

    /**
     * Record a request that threw, with the HTTP status when the exception carries a response.
     */
    protected function onException(RequestContext $context, Throwable $exception): void
    {
        $httpStatus = null;

        if (method_exists($exception, 'getResponse') && ($response = $exception->getResponse()) instanceof ResponseInterface) {
            $httpStatus = $response->getStatusCode();
        }

        resolve(Spectra::class)->recordFailure($context, $exception, $httpStatus);
    }

    /**
     * Read the body now when it can be rewound; otherwise let the application
     * read it first and receive the bytes as it does. A body the application
     * can't read to the end is recorded as a failure, not as a complete answer.
     *
     * @param  callable(string): void  $record
     */
    protected function withBody(RequestContext $context, ResponseInterface $response, callable $record): ResponseInterface
    {
        $body = $response->getBody();

        if ($body->isSeekable()) {
            $contents = (string) $body;
            $body->rewind();
            $record($contents);

            return $response;
        }

        $buffer = '';

        return $response->withBody(new TrackedStream(
            $body,
            function (string $bytes) use (&$buffer): void {
                $buffer .= $bytes;
            },
            function () use (&$buffer, $record): void {
                $record($buffer);
            },
            function (Throwable $exception) use ($context): void {
                resolve(Spectra::class)->recordFailure($context, $exception);
            },
        ));
    }

    /**
     * Wrap a streamed response body so each chunk feeds the streaming tracker
     * as the app reads it, and a body that breaks off is recorded as a failure.
     */
    protected function trackStream(RequestContext $context, ResponseInterface $response): ResponseInterface
    {
        $tracker = StreamingTracker::forContext($context);
        $parser = new StreamEventParser($response->getHeaderLine('Content-Type'));

        return $response->withBody(new TrackedStream(
            $response->getBody(),
            function (string $bytes) use ($parser, $tracker, $context): void {
                // A manual Spectra::stream() wrapped around this response gets
                // its first chunk from these bytes and claims the context then.
                // Offering it only while the body is being read keeps an
                // unread stream from being claimed by an unrelated tracker.
                if (! $context->streamClaimed) {
                    resolve(Spectra::class)->setPendingStreamContext($context);
                }

                foreach ($parser->push($bytes) as $event) {
                    if (! $context->streamClaimed) {
                        $tracker->ingest($event);
                    }
                }
            },
            function () use ($parser, $tracker, $context): void {
                foreach ($parser->finish() as $event) {
                    if (! $context->streamClaimed) {
                        $tracker->ingest($event);
                    }
                }

                resolve(Spectra::class)->clearPendingStreamContext($context);

                if (! $context->streamClaimed) {
                    $tracker->finish();
                }
            },
            function (Throwable $exception) use ($tracker, $context): void {
                resolve(Spectra::class)->clearPendingStreamContext($context);

                // A manual tracker that claimed the context sees the same
                // exception from its own loop and records it itself.
                if (! $context->streamClaimed) {
                    $tracker->fail($exception);
                }
            },
        ));
    }

    /**
     * Record a decoded response body, remembering or restoring async job details first.
     */
    protected function recordBody(RequestContext $context, string $rawBody): void
    {
        $providerInstance = resolve(ProviderRegistry::class)->provider($context->provider);
        $handler = $providerInstance?->resolveHandler($context->endpoint ?? '');

        if ($handler instanceof ReturnsBinaryResponse) {
            $context->rawResponseBody = $rawBody;
            $body = [];
        } else {
            try {
                $decoded = json_decode($rawBody, associative: true, depth: 512, flags: JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                $decoded = null;
            }

            $body = Value::map($decoded);
        }

        // A body of an unexpected shape must still be recorded, so these reads
        // are guarded on their own; ResponseProcessor guards the rest.
        $handler = rescue(fn () => $providerInstance?->resolveHandler($context->endpoint ?? '', $body));
        $jobId = rescue(fn () => $providerInstance?->extractResponseId($body, $context->endpoint ?? ''));

        if ($handler instanceof SkipsResponse && rescue(fn (): bool => $handler->shouldSkipResponse($body), rescue: false)) {
            // An async job was submitted or is still running; the poll that
            // sees it finish is recorded, and may not name the model or carry
            // the request body again.
            $this->rememberJob($context, $jobId);

            return;
        }

        // Only a poll needs the job restored: it carries no body (a GET) or
        // names no model. An ordinary call has both, and skips the cache read.
        if ($context->requestData === [] || $context->model === 'unknown') {
            $this->restoreJob($context, $providerInstance, $jobId);
        }

        resolve(Spectra::class)->recordSuccess($context, $body);
    }

    /**
     * Remember the job's model and request body (its length, resolution and
     * other priced options) for the poll that records it. A later poll only
     * adds to what the submit left: it doesn't replace a full model with the
     * prefix a result URL names, or a body with an empty one.
     */
    protected function rememberJob(RequestContext $context, ?string $jobId): void
    {
        if (blank($jobId)) {
            return;
        }

        // Without a cache the poll keeps whatever it can see.
        rescue(function () use ($context, $jobId): void {
            $job = $this->rememberedJob($context->provider, $jobId);
            $model = $context->model;

            if (filled($model) && $model !== 'unknown' && ! Str::startsWith($job['model'] ?? '', rtrim($model, '/').'/')) {
                $job['model'] = $model;
            }

            $request = resolve(RequestDataFilter::class)->withoutInlineFiles($context->requestData);

            if ($request !== []) {
                $job['request'] = $request;
            }

            if ($job !== []) {
                // Encrypted, because the body holds the prompt before any masking
                // and whether or not `store_prompts` lets it be stored.
                Cache::put($this->jobModelKey($context->provider, $jobId), ['encrypted' => Crypt::encrypt($job)], now()->addDay());
            }
        }, report: false);
    }

    /**
     * Use the model remembered from the job's submit request when the poll
     * doesn't name one, or names only a prefix of it (fal's result URLs drop
     * the model's sub-path, e.g. `fal-ai/flux` for `fal-ai/flux/dev`), and
     * the submit's body under the poll's own (usually empty) one.
     */
    protected function restoreJob(RequestContext $context, ?Provider $providerInstance, ?string $jobId): void
    {
        if (blank($jobId)) {
            return;
        }

        // Without a cache the poll keeps whatever it can see.
        $job = rescue(fn (): array => $this->rememberedJob($context->provider, $jobId), [], report: false);

        $remembered = $job['model'] ?? null;

        if ($remembered !== null && $remembered !== $context->model
            && ($context->model === 'unknown' || blank($context->model) || Str::startsWith($remembered, rtrim($context->model, '/').'/'))) {
            $context->model = $remembered;
        }

        if (isset($job['request'])) {
            $context->requestData = array_replace($job['request'], $context->requestData);

            if ($context->requestedPricingTier === null && $providerInstance instanceof ExtractsPricingTierFromRequest) {
                $context->requestedPricingTier = $providerInstance->extractPricingTierFromRequest($context->requestData);
            }
        }
    }

    /**
     * Get the model and request body remembered for an async job.
     *
     * Entries cached by earlier versions hold only the model, as a string,
     * or the job unencrypted.
     *
     * @return array{model?: string, request?: array<string, mixed>}
     */
    protected function rememberedJob(string $provider, string $jobId): array
    {
        $job = Cache::get($this->jobModelKey($provider, $jobId));

        if (is_string($job)) {
            return ['model' => $job];
        }

        if (is_array($job) && is_string($job['encrypted'] ?? null)) {
            $job = Crypt::decrypt($job['encrypted']);
        }

        if (! is_array($job)) {
            return [];
        }

        $remembered = [];

        if (is_string($job['model'] ?? null)) {
            $remembered['model'] = $job['model'];
        }

        if (is_array($job['request'] ?? null)) {
            $remembered['request'] = Value::map($job['request']);
        }

        return $remembered;
    }

    /**
     * Get the cache key that remembers an async job's model and request between submit and poll.
     */
    protected function jobModelKey(string $provider, string $jobId): string
    {
        return "spectra:job-model:{$provider}:".sha1($jobId);
    }

    /**
     * Record a provider error response as a failed request.
     */
    protected function recordHttpError(RequestContext $context, int $status, string $body): void
    {
        resolve(Spectra::class)->recordFailure($context, new ProviderErrorException(self::errorMessage($body, $status), $status), $status);
    }

    /**
     * Get the provider's error message from an error body, falling back to the raw body.
     */
    public static function errorMessage(string $body, int $status): string
    {
        $message = rescue(fn (): ?string => self::providerErrorMessage($body));

        if (filled($message)) {
            return $message;
        }

        $body = trim($body);

        return filled($body) ? Str::substr($body, 0, 2000) : "HTTP {$status}";
    }

    /**
     * Get the message field of a JSON error body.
     *
     * A message of another type gives null, and errorMessage() falls back
     * to the raw body.
     */
    protected static function providerErrorMessage(string $body): ?string
    {
        try {
            $decoded = json_decode($body, associative: true, depth: 512, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (! is_array($decoded)) {
            return null;
        }

        $error = $decoded['error'] ?? $decoded;
        $message = is_array($error)
            ? ($error['message'] ?? $error['detail'] ?? $decoded['message'] ?? $decoded['detail'] ?? null)
            : $error;

        return filled($message) && is_string($message) ? $message : null;
    }

    /**
     * Resolve the provider slug, detecting it from the request host when the middleware is 'auto'.
     */
    protected function resolveProvider(RequestInterface $request, ProviderRegistry $registry): ?string
    {
        if ($this->provider !== 'auto') {
            return $this->provider;
        }

        $host = $request->getUri()->getHost();
        $port = $request->getUri()->getPort();

        if (blank($host)) {
            return null;
        }

        $hostWithPort = $port ? "{$host}:{$port}" : $host;

        return $registry->detectProvider($hostWithPort)
            ?? $registry->detectProvider($host);
    }

    /**
     * Run a tracking step; report and swallow anything it throws.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T|null
     */
    protected function safely(callable $callback): mixed
    {
        try {
            return $callback();
        } catch (Throwable $throwable) {
            report($throwable);

            return null;
        }
    }
}

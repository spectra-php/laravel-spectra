<?php

declare(strict_types=1);

namespace Spectra\Providers\Google\Handlers;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Spectra\Concerns\MatchesParametricEndpoints;
use Spectra\Contracts\ExtractsModelFromRequest;
use Spectra\Contracts\ExtractsModelFromResponse;
use Spectra\Contracts\Handler;
use Spectra\Contracts\HasFinishReason;
use Spectra\Contracts\HasMedia;
use Spectra\Contracts\MatchesResponseShape;
use Spectra\Contracts\ReportsJobFailure;
use Spectra\Contracts\SkipsResponse;
use Spectra\Data\Metrics;
use Spectra\Data\VideoMetrics;
use Spectra\Enums\ModelType;
use Spectra\Providers\Google\ExtractsModelFromGoogleEndpoint;
use Spectra\Support\ApiKeyResolver;
use Spectra\Support\MediaPersister;
use Spectra\Support\Payload;
use Spectra\Support\Value;

/**
 * Veo video generation: the `predictLongRunning` job and the polls of its
 * operation. Only the finished operation is recorded.
 *
 * The cost is per second of video, read from `parameters.durationSeconds` of
 * the request. A poll is a separate GET without that body, so the submit's
 * body is remembered under the operation name and merged back into the poll
 * that finishes the job.
 */
class VideoHandler implements ExtractsModelFromRequest, ExtractsModelFromResponse, Handler, HasFinishReason, HasMedia, MatchesResponseShape, ReportsJobFailure, SkipsResponse
{
    use ExtractsModelFromGoogleEndpoint;
    use MatchesParametricEndpoints;

    /** Seconds to wait for a generated video to download. */
    protected const MEDIA_DOWNLOAD_TIMEOUT_SECONDS = 60;

    /** The host whose video downloads need the API key. */
    protected const GEMINI_API_HOST = 'generativelanguage.googleapis.com';

    /**
     * Get the model type this handler records.
     */
    public function modelType(): ModelType
    {
        return ModelType::Video;
    }

    /**
     * Get the Veo submit and operation poll endpoint paths.
     */
    public function endpoints(): array
    {
        return [
            '/{version}/models/{model}:predictLongRunning',
            '/{version}/models/{model}:fetchPredictOperation',
            // The Gemini API polls a Veo job with GET /v1beta/{operation.name}.
            '/{version}/models/{model}/operations/{operation}',
        ];
    }

    /**
     * Determine if the Veo operation is still running and should not be recorded yet.
     *
     * @param  array<string, mixed>  $responseData
     */
    public function shouldSkipResponse(array $responseData): bool
    {
        return ($responseData['done'] ?? false) !== true;
    }

    /**
     * Get the video count and billed seconds of a finished Veo operation.
     *
     * @param  array<string, mixed>  $requestData
     * @param  array<string, mixed>  $responseData
     */
    public function extractMetrics(array $requestData, array $responseData): Metrics
    {
        $samples = $this->extractSamples($responseData);
        $videoCount = count($samples);

        $durationSeconds = null;
        $requestedDuration = Value::get($requestData, 'parameters', 'durationSeconds')
            ?? Value::get($requestData, 'instances', 0, 'parameters', 'durationSeconds');

        if (is_numeric($requestedDuration) && $videoCount > 0) {
            $durationSeconds = Payload::float($requestedDuration) * $videoCount;
        }

        return new Metrics(
            video: new VideoMetrics(
                count: $videoCount,
                durationSeconds: $durationSeconds,
            ),
        );
    }

    /**
     * Get the model from the response's `modelVersion`.
     *
     * @param  array<string, mixed>  $response
     */
    public function extractModelFromResponse(array $response): ?string
    {
        $model = Value::stringOrNull($response['modelVersion'] ?? null);

        return filled($model) ? $model : null;
    }

    /**
     * Get the generated video URIs, one per line.
     *
     * @param  array<string, mixed>  $response
     */
    public function extractResponse(array $response): ?string
    {
        $samples = $this->extractSamples($response);

        if (blank($samples)) {
            return null;
        }

        $parts = [];

        foreach ($samples as $sample) {
            $uri = $sample['uri'] ?? null;

            if ($uri !== null) {
                $parts[] = $uri;
            } else {
                $parts[] = '[generated video]';
            }
        }

        return implode("\n", $parts);
    }

    /**
     * Get the error message of an operation that ended without a video (still HTTP 200).
     *
     * @param  array<string, mixed>  $responseData
     */
    public function extractFailure(array $responseData): ?string
    {
        $error = $responseData['error'] ?? null;

        if (! is_array($error)) {
            return null;
        }

        $message = $error['message'] ?? null;

        return is_string($message) && filled($message) ? $message : 'The Veo operation failed.';
    }

    /**
     * Get `COMPLETE`, `FAILED` or `PROCESSING` as the finish reason of a Veo operation.
     *
     * @param  array<string, mixed>  $response
     */
    public function extractFinishReason(array $response): ?string
    {
        if ($this->extractFailure($response) !== null) {
            return 'FAILED';
        }

        if (isset($response['done'])) {
            return $response['done'] ? 'COMPLETE' : 'PROCESSING';
        }

        return null;
    }

    /**
     * Determine if the body is a Veo operation or a finished Veo response.
     *
     * @param  array<string, mixed>  $data
     */
    public function matchesResponse(array $data): bool
    {
        if (Value::get($data, 'response', 'generateVideoResponse') !== null) {
            return true;
        }

        if (Value::get($data, 'response', 'videos') !== null) {
            return true;
        }

        if (isset($data['name'], $data['done'])) {
            $name = $data['name'];

            if (is_string($name) && Str::contains($name, 'veo')) {
                return true;
            }

            if (is_string($name) && Str::isMatch('#/models/[^/]+/operations/#', $name)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Download and store the generated videos and return their paths.
     *
     * @param  array<string, mixed>  $responseData
     * @return array<string>
     */
    public function storeMedia(string $requestId, array $responseData, ?string $rawBody = null): array
    {
        $samples = $this->extractSamples($responseData);

        if (blank($samples)) {
            return [];
        }

        $paths = [];

        foreach ($samples as $index => $sample) {
            $uri = $sample['uri'];

            if ($uri === null) {
                continue;
            }

            // One video that fails to download or store must not lose the others.
            $path = rescue(function () use ($requestId, $index, $uri) {
                $response = Http::withoutAITracking()
                    ->timeout(self::MEDIA_DOWNLOAD_TIMEOUT_SECONDS)
                    // Google's own host refuses a download without the key; no other host may see it.
                    ->when(parse_url($uri, PHP_URL_HOST) === self::GEMINI_API_HOST, fn (PendingRequest $request) => $request
                        ->withHeaders(['x-goog-api-key' => (string) resolve(ApiKeyResolver::class)->resolve('google')]))
                    ->get($uri);

                return $response->successful()
                    ? resolve(MediaPersister::class)->store($requestId, $index, $response->body(), 'mp4')
                    : null;
            });

            if ($path !== null) {
                $paths[] = $path;
            }
        }

        return $paths;
    }

    /**
     * Extract video samples from either response format.
     *
     * Supports:
     * - `response.generateVideoResponse.generatedSamples[].video.{uri,gcsUri}`
     * - `response.videos[].{gcsUri,uri}`
     *
     * @param  array<string, mixed>  $responseData
     * @return array<int, array{uri: string|null, mimeType: string}>
     */
    protected function extractSamples(array $responseData): array
    {
        $samples = data_get($responseData, 'response.generateVideoResponse.generatedSamples');

        if (is_array($samples) && $samples !== []) {
            return $this->videoSamples($samples, 'video.uri', 'video.gcsUri', 'video.mimeType');
        }

        $videos = data_get($responseData, 'response.videos');

        if (is_array($videos) && $videos !== []) {
            return $this->videoSamples($videos, 'gcsUri', 'uri', 'mimeType');
        }

        return [];
    }

    /**
     * Map raw video items to their URI and mime type.
     *
     * @param  array<mixed>  $items
     * @return array<int, array{uri: string|null, mimeType: string}>
     */
    protected function videoSamples(array $items, string $uriKey, string $fallbackUriKey, string $mimeTypeKey): array
    {
        return collect($items)
            ->filter(fn (mixed $item): bool => is_array($item))
            ->values()
            ->map(function (array $item) use ($uriKey, $fallbackUriKey, $mimeTypeKey): array {
                $uri = data_get($item, $uriKey);
                $uri = Value::stringOrNull($uri ?? data_get($item, $fallbackUriKey));

                return [
                    'uri' => filled($uri) ? $uri : null,
                    'mimeType' => Value::string(data_get($item, $mimeTypeKey), 'video/mp4'),
                ];
            })
            ->all();
    }
}

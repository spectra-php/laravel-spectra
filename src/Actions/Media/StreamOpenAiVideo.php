<?php

declare(strict_types=1);

namespace Spectra\Actions\Media;

use Illuminate\Support\Facades\Http;
use Spectra\Exceptions\MediaUnavailableException;
use Spectra\Providers\OpenAI\OpenAI;
use Spectra\Support\ApiKeyResolver;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Streams a Sora video's content from the OpenAI API to the browser. OpenAI
 * keeps the file, so Spectra fetches it on demand with the app's key, from
 * the same base URL the app's OpenAI client uses (a proxy or gateway when
 * one is configured).
 */
class StreamOpenAiVideo
{
    /**
     * Create a new stream OpenAI video action instance.
     */
    public function __construct(
        private readonly ApiKeyResolver $apiKeyResolver,
    ) {}

    /**
     * Get a download stream of the Sora video's content from the OpenAI API.
     *
     * @throws MediaUnavailableException when no OpenAI API key is configured, or OpenAI
     *                                   doesn't serve the video (it deletes one that expired)
     */
    public function __invoke(string $videoId): StreamedResponse
    {
        $apiKey = $this->apiKeyResolver->resolve('openai');

        throw_unless(filled($apiKey), MediaUnavailableException::class, 'OpenAI API key not configured.', 500);

        $response = Http::withoutAITracking()
            ->withToken($apiKey)
            ->withOptions(['stream' => true])
            ->get("{$this->apiKeyResolver->resolveApiUrl('openai', OpenAI::API_URL)}/videos/{$videoId}/content");

        throw_if($response->notFound() || $response->status() === 410, MediaUnavailableException::class, 'OpenAI no longer has this video.');
        throw_if($response->failed(), MediaUnavailableException::class, "OpenAI answered {$response->status()} for this video.", 502);

        $body = $response->toPsrResponse()->getBody();

        return response()->streamDownload(function () use ($body) {
            while (! $body->eof()) {
                echo $body->read(8192);
                flush();
            }
        }, "{$videoId}.mp4", ['Content-Type' => 'video/mp4']);
    }
}

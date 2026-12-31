<?php

declare(strict_types=1);

namespace Spectra\Providers\OpenAI;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Spectra\Providers\Concerns\ReadsImageTypes;
use Spectra\Support\MediaPersister;
use Spectra\Support\Value;

/**
 * Summarises and stores the images of an Images API response (`data[]`
 * with `b64_json` or a temporary `url`).
 */
trait StoresOpenAiImageMedia
{
    use ReadsImageTypes;

    /** Seconds to wait for a generated image to download. */
    protected const MEDIA_DOWNLOAD_TIMEOUT_SECONDS = 30;

    /**
     * Get the image URLs of the response, with a placeholder for base64 images.
     *
     * @param  array<string, mixed>  $response
     */
    public function extractResponse(array $response): ?string
    {
        if (! isset($response['data']) || ! is_array($response['data'])) {
            return null;
        }

        $urls = [];
        foreach ($response['data'] as $item) {
            $url = Value::stringOrNull(data_get($item, 'url'));

            if (filled($url)) {
                $urls[] = $url;
            } elseif (data_get($item, 'b64_json') !== null) {
                $urls[] = '[base64 image data]';
            }
        }

        return filled($urls) ? implode("\n", $urls) : null;
    }

    /**
     * Store the base64 or downloaded images and return their paths.
     *
     * @param  array<string, mixed>  $responseData
     * @return array<string>
     */
    public function storeMedia(string $requestId, array $responseData, ?string $rawBody = null): array
    {
        $persister = resolve(MediaPersister::class);
        $stored = [];

        $items = $responseData['data'] ?? null;

        foreach (is_array($items) ? $items : [] as $index => $item) {
            $encodedImage = data_get($item, 'b64_json');
            $url = data_get($item, 'url');

            if (is_string($encodedImage) && filled($encodedImage)) {
                $content = base64_decode($encodedImage, strict: true);

                if ($content === false || blank($content)) {
                    continue;
                }

                $path = $persister->tryStore($requestId, $index, $content, 'png');

                if ($path !== null) {
                    $stored[] = $path;
                }

                continue;
            }

            if (! is_string($url) || blank($url)) {
                continue;
            }

            // One image that fails to download or store must not lose the others.
            $path = rescue(function () use ($persister, $requestId, $index, $url) {
                $response = Http::withoutAITracking()->timeout(self::MEDIA_DOWNLOAD_TIMEOUT_SECONDS)->get($url);

                if (! $response->successful()) {
                    return null;
                }

                return $persister->store(
                    $requestId,
                    $index,
                    $response->body(),
                    $this->resolveImageExtension($url, $response->header('Content-Type')),
                );
            });

            if ($path !== null) {
                $stored[] = $path;
            }
        }

        return $stored;
    }

    /**
     * Resolve an image's file extension from its content type, then its URL, defaulting to png.
     */
    private function resolveImageExtension(string $url, ?string $contentType): string
    {
        $fromContentType = $this->imageExtension($contentType);

        if ($fromContentType !== null) {
            return $fromContentType;
        }

        $path = parse_url($url, PHP_URL_PATH);
        $extension = Str::lower(pathinfo(is_string($path) ? $path : '', PATHINFO_EXTENSION));
        $allowed = ['jpg', 'jpeg', 'png', 'webp', 'gif', 'bmp', 'avif', 'heic', 'heif'];

        if (in_array($extension, $allowed, strict: true)) {
            return $extension === 'jpeg' ? 'jpg' : $extension;
        }

        return 'png';
    }
}

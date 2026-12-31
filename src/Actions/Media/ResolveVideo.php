<?php

declare(strict_types=1);

namespace Spectra\Actions\Media;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spectra\Enums\ModelType;
use Spectra\Exceptions\MediaUnavailableException;
use Spectra\Models\SpectraRequest;
use Spectra\Support\Value;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The generated video of a request as a download stream: from the media disk
 * when it was persisted, or straight from OpenAI for Sora videos, which
 * OpenAI keeps until they expire.
 */
class ResolveVideo
{
    /**
     * Create a new resolve video action instance.
     */
    public function __construct(
        private readonly StreamOpenAiVideo $streamOpenAiVideo,
    ) {}

    /**
     * Get a download stream of the request's generated video.
     *
     * @throws MediaUnavailableException when the request has no video, or it expired
     */
    public function __invoke(string $id): StreamedResponse
    {
        $request = SpectraRequest::query()->findOrFail($id);

        throw_unless($request->model_type === ModelType::Video->value, MediaUnavailableException::class);
        throw_if($request->expires_at?->isPast() ?? false, MediaUnavailableException::class, 'Video has expired.', 410);

        // Serve from persisted media storage (Google Veo, xAI, Replicate, etc.)
        $media = $request->media_storage_path ?? [];

        if ($media !== []) {
            /** @var string $firstMediaPath */
            $firstMediaPath = $media[array_key_first($media)];

            return $this->streamFromStorage($firstMediaPath, $id);
        }

        // OpenAI Sora: stream from API
        if ($request->provider === 'openai') {
            $videoId = Value::stringOrNull($request->response['id'] ?? null);
            throw_unless(filled($videoId), MediaUnavailableException::class);

            return ($this->streamOpenAiVideo)($videoId);
        }

        throw new MediaUnavailableException('Video not available.');
    }

    /**
     * Stream a persisted video from the media disk with the mime type of its extension.
     */
    private function streamFromStorage(string $path, string $requestId): StreamedResponse
    {
        $disk = Storage::disk(Value::stringOrNull(config('spectra.storage.media.disk', 'local')));

        throw_unless($disk->exists($path), MediaUnavailableException::class);

        // Opened before the response is built: $disk->download() opens the file
        // after the 200 is sent, too late to say that it can't be read.
        $stream = $disk->readStream($path);

        throw_if($stream === null, MediaUnavailableException::class);

        // Handlers store videos under their real extension (mp4, webm, mov, …).
        $extension = Str::lower(pathinfo($path, PATHINFO_EXTENSION)) ?: 'mp4';
        $mimeType = match ($extension) {
            'webm' => 'video/webm',
            'mov' => 'video/quicktime',
            'avi' => 'video/x-msvideo',
            default => 'video/mp4',
        };

        return response()->streamDownload(function () use ($stream) {
            fpassthru($stream);
            fclose($stream);
        }, "{$requestId}.{$extension}", ['Content-Type' => $mimeType, 'Content-Length' => $disk->size($path)]);
    }
}

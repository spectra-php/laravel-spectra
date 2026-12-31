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
 * The generated video of a request as a download stream from the media disk.
 */
class ResolveVideo
{
    /**
     * Get a download stream of the request's generated video.
     *
     * @throws MediaUnavailableException when no copy of the video was saved, or it can't be read
     */
    public function __invoke(string $id): StreamedResponse
    {
        $request = SpectraRequest::query()->findOrFail($id);

        throw_unless($request->model_type === ModelType::Video->value, MediaUnavailableException::class);

        $media = $request->media_storage_path ?? [];

        if ($media !== []) {
            /** @var string $firstMediaPath */
            $firstMediaPath = $media[array_key_first($media)];

            return $this->streamFromStorage($firstMediaPath, $id);
        }

        // The date is about the provider's own copy; a saved one outlives it.
        throw_if($request->expires_at?->isPast() ?? false, MediaUnavailableException::class, 'Video has expired.', 410);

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

        return response()->streamDownload(function () use ($stream): void {
            fpassthru($stream);
            fclose($stream);
        }, "{$requestId}.{$extension}", ['Content-Type' => $mimeType, 'Content-Length' => $disk->size($path)]);
    }
}

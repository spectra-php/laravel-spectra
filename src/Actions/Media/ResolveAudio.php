<?php

declare(strict_types=1);

namespace Spectra\Actions\Media;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spectra\Data\MediaContent;
use Spectra\Enums\ModelType;
use Spectra\Exceptions\MediaUnavailableException;
use Spectra\Models\SpectraRequest;
use Spectra\Support\Value;

/**
 * The stored text-to-speech audio for one request, with its mime type and a
 * download name taken from the stored file's extension, never the client.
 */
class ResolveAudio
{
    /**
     * Get the stored text-to-speech audio of the request with its mime type and file name.
     *
     * @throws MediaUnavailableException when the request has no audio stored
     */
    public function __invoke(string $id): MediaContent
    {
        $request = SpectraRequest::query()->findOrFail($id);

        throw_unless($request->model_type === ModelType::Tts->value, MediaUnavailableException::class);

        $media = $request->media_storage_path ?? [];

        throw_if($media === [], MediaUnavailableException::class, 'No audio file stored for this request.');

        /** @var string $path */
        $path = $media[array_key_first($media)];
        $disk = Value::stringOrNull(config('spectra.storage.media.disk', 'local'));
        $content = Storage::disk($disk)->get($path);

        throw_unless(filled($content), MediaUnavailableException::class);

        return new MediaContent(
            content: $content,
            mime_type: $this->resolveMimeType($path),
            filename: "{$request->id}.{$this->resolveExtension($path)}",
        );
    }

    /**
     * Get the audio mime type for the stored file's extension.
     */
    private function resolveMimeType(string $path): string
    {
        $extension = Str::lower(pathinfo($path, PATHINFO_EXTENSION));

        return match ($extension) {
            'mp3' => 'audio/mpeg',
            'wav' => 'audio/wav',
            'opus' => 'audio/opus',
            'aac' => 'audio/aac',
            'flac' => 'audio/flac',
            'pcm' => 'audio/pcm',
            'ulaw' => 'audio/basic',
            'alaw' => 'audio/x-alaw-basic',
            'ogg' => 'audio/ogg',
            default => 'audio/mpeg',
        };
    }

    /**
     * Get the stored file's extension, defaulting to mp3.
     */
    private function resolveExtension(string $path): string
    {
        return Str::lower(pathinfo($path, PATHINFO_EXTENSION)) ?: 'mp3';
    }
}

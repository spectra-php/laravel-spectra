<?php

declare(strict_types=1);

namespace Spectra\Support;

use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Writes generated media (images, audio, video) to the configured media disk
 * under one folder per request, so the dashboard can serve it after the
 * provider's own copy expires. Handlers store the real file extension; the
 * dashboard derives the mime type from it.
 */
class MediaPersister
{
    /**
     * Store a generated media file on the configured disk and return its path.
     *
     * @throws RuntimeException when the disk refuses the file, so no row points at a file that isn't there
     */
    public function store(string $requestId, int $index, string $content, string $extension): string
    {
        $disk = Value::stringOrNull(config('spectra.storage.media.disk', 'local'));
        $basePath = Value::string(config('spectra.storage.media.path', 'spectra-media'));
        $path = "{$basePath}/{$requestId}/{$index}.{$extension}";

        // A disk that doesn't throw answers false instead.
        throw_unless(Storage::disk($disk)->put($path, $content), RuntimeException::class, "Spectra could not write {$path} to the media disk.");

        return $path;
    }

    /**
     * Store one of several files a call generated and return its path. A
     * failure is reported and gives null, so it doesn't lose the other files.
     */
    public function tryStore(string $requestId, int $index, string $content, string $extension): ?string
    {
        return rescue(fn (): string => $this->store($requestId, $index, $content, $extension));
    }
}

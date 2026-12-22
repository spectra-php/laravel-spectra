<?php

declare(strict_types=1);

namespace Spectra\Providers\Concerns;

use Illuminate\Support\Str;

/**
 * Names the file of a generated image after its content type, so every
 * provider stores the same type under the same extension.
 */
trait ReadsImageTypes
{
    /**
     * Get the file extension of an image content type (its parameters are
     * ignored), or null for a type that is unknown or missing.
     */
    protected function imageExtension(?string $contentType): ?string
    {
        return match (Str::lower(trim(Str::before((string) $contentType, ';')))) {
            'image/jpeg', 'image/jpg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            'image/gif' => 'gif',
            'image/bmp' => 'bmp',
            'image/tiff' => 'tiff',
            'image/avif' => 'avif',
            'image/heic' => 'heic',
            'image/heif' => 'heif',
            'image/svg+xml' => 'svg',
            default => null,
        };
    }
}

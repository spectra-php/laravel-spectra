<?php

declare(strict_types=1);

namespace Spectra\Exceptions;

use RuntimeException;

/**
 * Thrown when a request's image, audio or video can't be served. Its code is
 * the HTTP status the dashboard answers with.
 */
class MediaUnavailableException extends RuntimeException
{
    /**
     * Create a new media unavailable exception instance.
     */
    public function __construct(string $message = '', int $code = 404)
    {
        parent::__construct($message, $code);
    }
}

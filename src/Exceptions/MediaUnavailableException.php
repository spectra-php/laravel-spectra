<?php

declare(strict_types=1);

namespace Spectra\Exceptions;

use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Thrown when a request's image, audio or video can't be served. Laravel
 * answers with its status: 404 unless another is given.
 */
class MediaUnavailableException extends HttpException
{
    /**
     * Create a new media unavailable exception instance.
     */
    public function __construct(string $message = '', int $status = 404)
    {
        parent::__construct($status, $message);
    }
}

<?php

declare(strict_types=1);

namespace Spectra\Exceptions;

use RuntimeException;
use Spectra\Data\ChatResult;

/**
 * Thrown when a judge's provider gave no answer. A provider that is down or
 * busy is worth another try; one that refused the call (a wrong key or model)
 * refuses it every time.
 */
class JudgeFailedException extends RuntimeException
{
    /** Statuses worth another try: a timeout and a rate limit, besides every 5xx. */
    protected const RETRYABLE_STATUSES = [408, 429];

    /**
     * Create a new judge failed exception instance.
     */
    public function __construct(string $message, public readonly bool $isRetryable)
    {
        parent::__construct($message);
    }

    /**
     * Create the exception from the failed call of a judge.
     */
    public static function fromResult(string $judge, ChatResult $result): self
    {
        $status = $result->status_code;
        $answer = $status === null ? 'could not be reached' : "answered {$status}";
        $error = str((string) $result->error_message)->limit(300)->toString();

        return new self(
            "The provider of the Spectra judge [{$judge}] {$answer}: {$error}",
            $status === null || $status >= 500 || in_array($status, self::RETRYABLE_STATUSES, strict: true),
        );
    }
}

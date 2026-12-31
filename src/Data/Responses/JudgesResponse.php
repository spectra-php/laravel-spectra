<?php

declare(strict_types=1);

namespace Spectra\Data\Responses;

use Spectra\Data\DataTransferObject;
use Spectra\Data\JudgeSummary;

/**
 * The Evals screen's Judges card: every configured judge, or the mistake in
 * the config that keeps them all from grading.
 */
readonly class JudgesResponse extends DataTransferObject
{
    /**
     * Create a new judges response instance.
     *
     * @param  list<JudgeSummary>  $judges
     */
    public function __construct(
        public array $judges,
        public ?string $error = null,
    ) {}
}

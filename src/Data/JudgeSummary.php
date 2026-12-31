<?php

declare(strict_types=1);

namespace Spectra\Data;

/**
 * One judge on the Evals screen: what it grades and how, what it did and
 * spent today, and why it isn't grading, if it isn't.
 */
readonly class JudgeSummary extends DataTransferObject
{
    /**
     * Create a new judge summary instance.
     *
     * @param  float  $sample  The share of traces it grades, from 0 to 1
     * @param  array<string, mixed>  $filter
     * @param  int  $calls_today  Calls it sent to its model today
     * @param  string|null  $unavailable_reason  Null when it can grade
     */
    public function __construct(
        public string $name,
        public string $provider,
        public string $model,
        public string $question,
        public string $score,
        public float $sample,
        public array $filter,
        public int $calls_today,
        public float $spent_today_in_cents,
        public float $daily_limit_in_cents,
        public bool $has_reached_limit,
        public ?string $unavailable_reason,
    ) {}
}

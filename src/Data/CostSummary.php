<?php

declare(strict_types=1);

namespace Spectra\Data;

/**
 * What was spent in a period: the total over successful calls, how many calls
 * there were, how many failed (they count, but cost nothing), how many
 * succeeded at $0 because their model has no price, and, when asked for, the
 * same per group.
 */
readonly class CostSummary extends DataTransferObject
{
    /**
     * Create a new cost summary instance.
     *
     * @param  float  $cost_in_cents  The cost of the successful calls, in cents of the configured currency.
     * @param  int  $requests  Every call in the period, failed ones included.
     * @param  int  $failed_requests  Calls that failed; they cost nothing.
     * @param  int  $unpriced_requests  Successful calls recorded at $0 because their model has no price.
     * @param  list<array<string, mixed>>  $groups  One row per group, each with `requests` and `cost_in_cents`.
     */
    public function __construct(
        public float $cost_in_cents,
        public int $requests,
        public int $failed_requests,
        public int $unpriced_requests,
        public array $groups = [],
    ) {}
}

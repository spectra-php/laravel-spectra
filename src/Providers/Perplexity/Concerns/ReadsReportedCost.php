<?php

declare(strict_types=1);

namespace Spectra\Providers\Perplexity\Concerns;

use Spectra\Support\Payload;

/**
 * Reads the cost Perplexity reports in a response's `usage` object.
 *
 * `usage.cost.total_cost` is the list price of the request in US dollars:
 * its tokens plus the search and tool fees. Account discounts and credits
 * are not in it.
 */
trait ReadsReportedCost
{
    /**
     * Get the reported cost in US cents, or null when the usage has none.
     *
     * @param  array<string, mixed>  $usage
     */
    public function costFromUsage(array $usage): ?float
    {
        $cost = is_array($usage['cost'] ?? null) ? ($usage['cost']['total_cost'] ?? null) : null;

        return is_numeric($cost) ? Payload::float($cost) * 100 : null;
    }
}

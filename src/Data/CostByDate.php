<?php

declare(strict_types=1);

namespace Spectra\Data;

use Illuminate\Support\Collection;
use Spectra\Models\SpectraRequest;
use Spectra\Support\Value;

/**
 * One day's cost on a cost-per-day chart, in cents over successful requests.
 */
readonly class CostByDate extends DataTransferObject
{
    /**
     * Create a new cost by date instance.
     */
    public function __construct(
        public string $date,
        public float $cost,
    ) {}

    /**
     * Build one row per day from the cost-per-day aggregate rows.
     *
     * @param  Collection<int, SpectraRequest>  $items
     * @return Collection<int, self>
     */
    public static function fromCollection(Collection $items): Collection
    {
        return $items->map(fn (SpectraRequest $item): CostByDate => new self(
            date: Value::string($item->date),
            cost: Value::float($item->cost),
        ));
    }
}

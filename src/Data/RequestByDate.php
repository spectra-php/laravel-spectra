<?php

declare(strict_types=1);

namespace Spectra\Data;

use Illuminate\Support\Collection;
use Spectra\Models\SpectraRequest;
use Spectra\Support\Value;

/**
 * One day's request count on a requests-per-day chart, failures included.
 */
readonly class RequestByDate extends DataTransferObject
{
    /**
     * Create a new request by date instance.
     */
    public function __construct(
        public string $date,
        public int $count,
    ) {}

    /**
     * Build one row per day from the requests-per-day aggregate rows.
     *
     * @param  Collection<int, SpectraRequest>  $items
     * @return Collection<int, self>
     */
    public static function fromCollection(Collection $items): Collection
    {
        return $items->map(fn (SpectraRequest $item): RequestByDate => new self(
            date: Value::string($item->date),
            count: Value::int($item->count),
        ));
    }
}

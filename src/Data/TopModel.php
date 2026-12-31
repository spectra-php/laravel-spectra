<?php

declare(strict_types=1);

namespace Spectra\Data;

use Illuminate\Support\Collection;
use Spectra\Models\SpectraRequest;
use Spectra\Support\Value;

/**
 * One of the overview's most used models: its request count and the cost of
 * successful requests.
 */
readonly class TopModel extends DataTransferObject
{
    /**
     * Create a new top model instance.
     */
    public function __construct(
        public string $model,
        public ?string $provider,
        public int $count,
        public float $cost,
    ) {}

    /**
     * Build one row per model from the most-used-models aggregate rows.
     *
     * @param  Collection<int, SpectraRequest>  $items
     * @return Collection<int, self>
     */
    public static function fromCollection(Collection $items): Collection
    {
        return $items->map(fn (SpectraRequest $item): TopModel => new self(
            model: $item->model,
            provider: $item->provider,
            count: Value::int($item->count),
            cost: Value::float($item->cost),
        ));
    }
}

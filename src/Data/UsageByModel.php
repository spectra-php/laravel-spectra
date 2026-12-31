<?php

declare(strict_types=1);

namespace Spectra\Data;

use Illuminate\Support\Collection;
use Spectra\Models\SpectraRequest;
use Spectra\Support\Value;

/**
 * One model's usage for a trackable under one provider: requests, tokens and the cost of
 * successful requests.
 */
readonly class UsageByModel extends DataTransferObject
{
    /**
     * Create a new usage by model instance.
     */
    public function __construct(
        public string $model,
        public ?string $provider,
        public int $requests,
        public int $tokens,
        public float $cost,
    ) {}

    /**
     * Build one row per provider and model from a trackable's aggregate rows.
     *
     * @param  Collection<int, SpectraRequest>  $items
     * @return Collection<int, self>
     */
    public static function fromCollection(Collection $items): Collection
    {
        return $items->map(fn (SpectraRequest $item): UsageByModel => new self(
            model: $item->model,
            provider: $item->provider,
            requests: Value::int($item->requests),
            tokens: Value::int($item->tokens_sum),
            cost: Value::float($item->cost),
        ));
    }
}

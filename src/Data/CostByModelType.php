<?php

declare(strict_types=1);

namespace Spectra\Data;

use Illuminate\Support\Collection;
use Spectra\Enums\ModelType;
use Spectra\Models\SpectraRequest;
use Spectra\Support\Value;

/**
 * One row of the costs screen's per-model-type table: requests (failures
 * included), usage, and the cost of successful requests.
 */
readonly class CostByModelType extends DataTransferObject
{
    /**
     * Create a new cost by model type instance.
     */
    public function __construct(
        public string $model_type,
        public string $label,
        public int $requests,
        public int $tokens,
        public int $images,
        public int $videos,
        public int $input_characters,
        public float $duration_seconds,
        public float $cost,
    ) {}

    /**
     * Build one row per model type, with its label, from the per-type aggregate rows.
     *
     * @param  Collection<int, SpectraRequest>  $items
     * @return Collection<int, self>
     */
    public static function fromCollection(Collection $items): Collection
    {
        return $items->map(fn (SpectraRequest $item): CostByModelType => new self(
            model_type: $item->model_type ?? 'unknown',
            label: ModelType::labelFor($item->model_type),
            requests: Value::int($item->requests),
            tokens: Value::int($item->tokens_sum),
            images: Value::int($item->images_sum),
            videos: Value::int($item->videos_sum),
            input_characters: Value::int($item->input_characters_sum),
            duration_seconds: Value::float($item->duration_seconds_sum),
            cost: Value::float($item->cost),
        ));
    }
}

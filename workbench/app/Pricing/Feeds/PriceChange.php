<?php

declare(strict_types=1);

namespace Workbench\App\Pricing\Feeds;

/**
 * One price that differs between a price feed and the catalog, in cents.
 */
final readonly class PriceChange
{
    /**
     * Create a new price change for one model, tier and price field.
     */
    public function __construct(
        public string $model,
        public string $tier,
        public ?int $aboveInputTokens,
        public string $field,
        public ?float $old,
        public float $new,
        public string $unit,
    ) {}
}

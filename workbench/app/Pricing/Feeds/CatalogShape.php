<?php

declare(strict_types=1);

namespace Workbench\App\Pricing\Feeds;

use Illuminate\Support\Arr;
use Spectra\Enums\PricingTier;
use Spectra\Pricing\ProviderPricing;

/**
 * The tiers and price fields a provider's catalog uses.
 *
 * A price feed is read only for them: a price the catalog never bills with
 * (OpenAI's 12-hour cache write) would only make a model look changed. Feeds
 * and catalogs name the same tier differently (one's "fast" is the other's
 * `priority`), so a tier the catalog lacks falls back to its synonym.
 */
final readonly class CatalogShape
{
    /** Feed row field => tier field. */
    public const array FIELDS = [
        'input' => 'input_price',
        'output' => 'output_price',
        'cached_input' => 'cached_input_price',
        'cache_write_5m' => 'cache_write_5m_price',
        'cache_write_1h' => 'cache_write_1h_price',
        'audio_input' => 'audio_input_price',
        'audio_output' => 'audio_output_price',
        'image_input' => 'image_input_price',
        'image_output' => 'image_output_price',
        'price_per_unit' => 'price_per_unit',
    ];

    /** Tiers that are the same thing under another name, depending on the provider. */
    private const array TIER_SYNONYMS = [
        'fast' => 'priority',
        'priority' => 'fast',
    ];

    /**
     * Create a new catalog shape from the tiers and price fields a catalog uses.
     *
     * @param  array<int, string>  $tiers
     * @param  list<string>  $fields  Tier fields (input_price, ...).
     */
    public function __construct(
        public array $tiers,
        public array $fields,
    ) {}

    /**
     * Create the shape of the tiers and price fields a catalog uses.
     *
     * A catalog without models (a provider of your own) allows everything.
     */
    public static function of(ProviderPricing $pricing): self
    {
        $tiers = [];
        $fields = ['input_price' => true, 'output_price' => true];

        foreach ($pricing->models() as $definition) {
            foreach ($definition->toTiersArray() as $row) {
                $tiers[$row['tier']] = true;

                foreach (ProviderPricing::PRICE_FIELDS as $field) {
                    if ($row[$field] !== null) {
                        $fields[$field] = true;
                    }
                }
            }
        }

        if ($tiers === []) {
            return new self(Arr::pluck(PricingTier::cases(), 'value'), array_values(self::FIELDS));
        }

        return new self(
            array_values(collect(PricingTier::cases())->pluck('value')->filter(fn (string $tier): bool => isset($tiers[$tier]))->all()),
            array_values(Arr::where(self::FIELDS, fn (string $field): bool => isset($fields[$field]))),
        );
    }

    /**
     * Get the catalog tier a feed's tier label stands for, or null when the
     * catalog has neither the tier nor a synonym of it.
     */
    public function resolveTier(string $tier): ?string
    {
        if (in_array($tier, $this->tiers, strict: true)) {
            return $tier;
        }

        $synonym = self::TIER_SYNONYMS[$tier] ?? null;

        return $synonym !== null && in_array($synonym, $this->tiers, strict: true) ? $synonym : null;
    }

    /**
     * Determine if the catalog uses this tier price field, so a feed's value for it counts.
     */
    public function allowsField(string $field): bool
    {
        return in_array($field, $this->fields, strict: true);
    }
}

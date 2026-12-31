<?php

declare(strict_types=1);

namespace Workbench\App\Pricing;

/**
 * One difference between the pricing catalog and models.dev. Prices are in
 * cents per 1M tokens.
 */
final readonly class DriftFinding
{
    public const string PRICE = 'price';

    public const string MISSING = 'missing';

    private function __construct(
        public string $kind,
        public string $provider,
        public string $model,
        public string $field,
        public ?float $spectra,
        public ?float $modelsDev,
        public ?float $modelsDevOutput = null,
    ) {}

    public static function price(string $provider, string $model, string $field, float $spectra, float $modelsDev): self
    {
        return new self(self::PRICE, $provider, $model, $field, $spectra, $modelsDev);
    }

    public static function missing(string $provider, string $model, ?float $input, ?float $output): self
    {
        return new self(self::MISSING, $provider, $model, 'model', spectra: null, modelsDev: $input, modelsDevOutput: $output);
    }

    /**
     * Identifies the finding in the baseline.
     */
    public function key(): string
    {
        return "{$this->provider}|{$this->model}|{$this->field}";
    }

    /**
     * What the baseline records, so the finding comes back when models.dev
     * changes its price.
     */
    public function baselineValue(): ?float
    {
        return $this->kind === self::PRICE ? $this->modelsDev : null;
    }
}

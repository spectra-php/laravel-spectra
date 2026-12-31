<?php

declare(strict_types=1);

namespace Spectra\Support\Pricing;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use JsonException;
use RuntimeException;
use Spectra\Pricing\ProviderPricing;
use Spectra\Support\Value;

/**
 * Reads and writes a pricing file (JSON): the catalog bundled with Spectra,
 * or the app's own file of prices that replace bundled models.
 *
 * Shape:
 *
 *     {
 *         "generated_at": "2026-10-31T09:00:00+00:00",
 *         "providers": {
 *             "openai": {
 *                 "currency": "USD",
 *                 "sources": ["https://developers.openai.com/api/docs/pricing"],
 *                 "tool_calls": {"web_search_call": 1.0},
 *                 "models": {
 *                     "gpt-4o": {
 *                         "display_name": "GPT-4o",
 *                         "capabilities": ["text"],
 *                         "tiers": [{"tier": "standard", "input_price": 250, "output_price": 1000}]
 *                     }
 *                 }
 *             }
 *         }
 *     }
 *
 * Prices are cents per 1M tokens (or per unit) of the provider's currency.
 * A provider in an app's own file may also carry `notes` of its own and
 * `scraped_at` (set by the pre-4.3 scrape), which are kept and not read.
 */
class PricingFile
{
    /**
     * Create a new pricing file instance for the given path.
     */
    public function __construct(
        protected string $path,
    ) {}

    /**
     * Get the catalog bundled with the package.
     */
    public static function bundled(): self
    {
        return new self(dirname(__DIR__, 3).'/resources/pricing/catalog.json');
    }

    /**
     * Determine if a path names a file on its own, on Unix or Windows, rather
     * than one relative to the app or the current folder.
     */
    public static function isAbsolutePath(string $path): bool
    {
        return Str::startsWith($path, ['/', '\\']) || Str::isMatch('/^[A-Za-z]:[\\\\\/]/', $path);
    }

    /**
     * Get the path of the pricing file.
     */
    public function path(): string
    {
        return $this->path;
    }

    /**
     * Determine if the pricing file exists.
     */
    public function exists(): bool
    {
        return File::exists($this->path);
    }

    /**
     * Get the decoded file, or an empty catalog when it doesn't exist yet.
     *
     * @return array<string, mixed>
     *
     * @throws RuntimeException When the file isn't a valid pricing file.
     */
    public function read(): array
    {
        if (! $this->exists()) {
            return ['providers' => []];
        }

        return self::decode(File::get($this->path), $this->path);
    }

    /**
     * Decode the contents of a pricing file.
     *
     * @param  string  $origin  Where the contents come from, for the error.
     * @return array<string, mixed>
     *
     * @throws RuntimeException When the contents aren't a valid pricing file.
     */
    public static function decode(string $json, string $origin): array
    {
        try {
            $prices = json_decode($json, associative: true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $jsonException) {
            throw new RuntimeException("{$origin} is not valid JSON: {$jsonException->getMessage()}", $jsonException->getCode(), previous: $jsonException);
        }

        throw_if(! is_array($prices) || ! is_array($prices['providers'] ?? null), RuntimeException::class, "{$origin} has no \"providers\" object.");

        return Value::map($prices);
    }

    /**
     * Count the models in a decoded pricing file.
     *
     * @param  array<string, mixed>  $prices
     */
    public static function countModels(array $prices): int
    {
        return collect((array) ($prices['providers'] ?? []))
            ->sum(fn (mixed $section): int => is_array($section) && is_array($section['models'] ?? null) ? count($section['models']) : 0);
    }

    /**
     * Write the prices as compact JSON, creating the folder if needed.
     *
     * @param  array<string, mixed>  $data
     */
    public function write(array $data): void
    {
        File::ensureDirectoryExists(dirname($this->path));
        File::put($this->path, $this->encode($data));
    }

    /**
     * Encode the prices with one model per line and no other whitespace
     * inside a model.
     *
     * Pretty-printed, the bundled catalog is over twice the size. Fully
     * minified it would be one line, so every diff would show the whole file
     * as changed; one line per model keeps a price change a one-line diff.
     *
     * @param  array<string, mixed>  $data
     */
    public function encode(array $data): string
    {
        $lines = [];

        foreach ($data as $key => $value) {
            $lines[] = $key === 'providers' && is_array($value) && $value !== []
                ? '    "providers": '.$this->encodeProviders($value)
                : "    {$this->compact($key)}: {$this->compact($value)}";
        }

        return "{\n".implode(",\n", $lines)."\n}\n";
    }

    /**
     * Encode the provider sections, each key on its own line and each model on one line.
     *
     * @param  array<array-key, mixed>  $providers
     */
    protected function encodeProviders(array $providers): string
    {
        $sections = [];

        foreach ($providers as $provider => $section) {
            if (! is_array($section)) {
                $sections[] = "        {$this->compact((string) $provider)}: {$this->compact($section)}";

                continue;
            }

            $lines = [];

            foreach ($section as $key => $value) {
                if ($key !== 'models' || ! is_array($value) || $value === []) {
                    $encoded = $key === 'models' && $value === [] ? '{}' : $this->compact($value);
                    $lines[] = "            {$this->compact((string) $key)}: {$encoded}";

                    continue;
                }

                $models = [];
                foreach ($value as $id => $model) {
                    $models[] = "                {$this->compact((string) $id)}: {$this->compact($model)}";
                }

                $lines[] = "            \"models\": {\n".implode(",\n", $models)."\n            }";
            }

            $sections[] = "        {$this->compact((string) $provider)}: {\n".implode(",\n", $lines)."\n        }";
        }

        return "{\n".implode(",\n", $sections)."\n    }";
    }

    /**
     * Encode a value as JSON on one line.
     */
    protected function compact(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /**
     * Get one catalog per provider in the file.
     *
     * `$base` holds the bundled catalogs the file's entries replace models
     * in. A provider whose currency differs from its base catalog is skipped:
     * its models would be converted with the wrong exchange rate. Problems
     * are logged instead of thrown, so cost tracking keeps the base prices.
     *
     * @param  array<string, ProviderPricing>  $base  Provider slug => bundled catalog.
     * @return list<ProviderPricing>
     */
    public function catalogs(array $base = []): array
    {
        if (! $this->exists()) {
            Log::warning("Spectra: the pricing file {$this->path} doesn't exist; the models it would price keep the bundled prices.");

            return [];
        }

        try {
            $providers = Value::array($this->read()['providers']);
        } catch (RuntimeException $runtimeException) {
            Log::warning("Spectra: {$runtimeException->getMessage()} The models it would price keep the bundled prices.");

            return [];
        }

        return self::catalogsFrom($providers, $this->path, $base);
    }

    /**
     * Get one catalog per provider section, skipping the ones that can't be used with a warning.
     *
     * @param  array<array-key, mixed>  $providers  Provider slug => section of a pricing file.
     * @param  string  $origin  Where the sections come from, for warnings.
     * @param  array<string, ProviderPricing>  $base  Provider slug => bundled catalog.
     * @return list<ProviderPricing>
     */
    public static function catalogsFrom(array $providers, string $origin, array $base = []): array
    {
        $catalogs = [];

        foreach ($providers as $provider => $section) {
            $provider = (string) $provider;

            if (! is_array($section) || ! is_array($section['models'] ?? null)) {
                Log::warning("Spectra: the pricing file {$origin} has no models for {$provider}; skipped.");

                continue;
            }

            $catalog = ProviderPricing::fromSection($provider, Value::map($section), $base[$provider] ?? null, $origin);
            $baseCurrency = isset($base[$provider]) ? Str::upper($base[$provider]->currency()) : null;

            if ($baseCurrency !== null && $catalog->currency() !== $baseCurrency) {
                Log::warning("Spectra: the pricing file {$origin} lists {$provider} prices in {$catalog->currency()}, but the bundled catalog is in {$baseCurrency}; using the bundled prices.");

                continue;
            }

            $catalogs[] = $catalog;
        }

        return $catalogs;
    }
}

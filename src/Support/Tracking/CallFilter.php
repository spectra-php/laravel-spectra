<?php

declare(strict_types=1);

namespace Spectra\Support\Tracking;

use Illuminate\Database\Eloquent\Builder;
use InvalidArgumentException;
use Spectra\Models\SpectraRequest;
use Spectra\Support\Pricing\PricingLookup;
use Spectra\Support\ProviderRegistry;
use Spectra\Support\Value;

/**
 * Which calls a review queue or a judge takes as they are recorded: the ones
 * that match its `filter`, in the share of traces its `sample` names. Decided
 * from the call itself, with no query.
 */
readonly class CallFilter
{
    /** The keys a filter can name. */
    public const KEYS = ['provider', 'model', 'prompt_name', 'prompt_version', 'tag', 'origin', 'failed'];

    /**
     * Create a new call filter instance.
     *
     * @param  string  $seed  Picks a share of traces of its own for each queue or judge
     * @param  float  $sample  The share of traces taken, from 0 to 1
     * @param  array<string, mixed>  $criteria  By key; a call must match every one
     */
    public function __construct(
        public string $seed,
        public float $sample = 0.0,
        public array $criteria = [],
    ) {}

    /**
     * Build a filter from the `filter` and `sample` of a config entry, failing loudly on a typo.
     *
     * @param  array<string, mixed>  $config
     * @param  string  $owner  What the filter belongs to, for the error message
     * @param  list<string>  $keys  The keys the filter can name
     */
    public static function fromConfig(string $seed, array $config, string $owner, array $keys = self::KEYS): self
    {
        $criteria = Value::map((array) ($config['filter'] ?? []));
        $unknown = collect($criteria)->keys()->diff($keys);
        throw_if($unknown->isNotEmpty(), InvalidArgumentException::class, "The {$owner} has an unknown filter [{$unknown->implode(', ')}]. Use ".implode(', ', $keys).'.');

        return new self(
            seed: $seed,
            sample: min(1.0, max(0.0, Value::float($config['sample'] ?? 0))),
            criteria: $criteria,
        );
    }

    /**
     * Determine if the call is taken: it matches the filter, and its trace
     * falls in the sampled share (picked by trace id, so every call of a
     * trace gets the same answer).
     */
    public function samples(RequestContext $context, bool $failed): bool
    {
        if ($this->sample <= 0.0 || ! $this->matches($context, $failed)) {
            return false;
        }

        return $this->sample >= 1.0 || (crc32("{$this->seed}|{$context->traceId}") % 10_000) < $this->sample * 10_000;
    }

    /**
     * Narrow a query to the stored calls that match every key of the filter.
     * A stored model is its display name in the catalog, and its snapshot the
     * provider's id, so a model is looked for under both.
     *
     * @param  Builder<SpectraRequest>  $calls
     * @return Builder<SpectraRequest>
     */
    public function constrain(Builder $calls): Builder
    {
        foreach ($this->criteria as $key => $expected) {
            $values = array_values(array_map(Value::string(...), (array) $expected));

            match ($key) {
                'provider', 'prompt_name', 'prompt_version', 'origin' => $calls->whereIn($key, $values),
                'model' => $calls->where(fn (Builder $model) => $model
                    ->whereIn('snapshot', $values)
                    ->orWhereIn('model', [...$values, ...$this->displayNames($values)])),
                'tag' => $calls->withAnyTags($values),
                'failed' => (bool) $expected ? $calls->failed() : $calls->successful(),
                default => throw new InvalidArgumentException("The filter [{$key}] is unknown."),
            };
        }

        return $calls;
    }

    /**
     * Get the catalog's display names of these model ids, at any provider.
     *
     * @param  list<string>  $models
     * @return list<string>
     */
    protected function displayNames(array $models): array
    {
        $pricing = resolve(PricingLookup::class);

        return array_values(collect(resolve(ProviderRegistry::class)->slugs())
            ->crossJoin($models)
            ->map(fn (array $pair): ?string => $pricing->getDisplayName(Value::string($pair[0]), Value::string($pair[1])))
            ->filter()
            ->unique()
            ->all());
    }

    /**
     * Determine if the call matches every key of the filter.
     */
    protected function matches(RequestContext $context, bool $failed): bool
    {
        foreach ($this->criteria as $key => $expected) {
            $isMatch = match ($key) {
                'provider' => in_array($context->provider, (array) $expected, strict: true),
                'model' => in_array($context->model, (array) $expected, strict: true) || in_array($context->snapshot, (array) $expected, strict: true),
                'prompt_name' => in_array($context->promptName, (array) $expected, strict: true),
                // A version is stored as text, and a config file may well say `3`.
                'prompt_version' => collect((array) $expected)->contains(fn (mixed $version): bool => Value::string($version) === $context->promptVersion),
                'tag' => array_intersect($context->tags, array_map(Value::string(...), (array) $expected)) !== [],
                'origin' => in_array($context->origin, (array) $expected, strict: true),
                'failed' => $failed === (bool) $expected,
                default => false,
            };

            if (! $isMatch) {
                return false;
            }
        }

        return true;
    }
}

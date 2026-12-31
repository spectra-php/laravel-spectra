<?php

declare(strict_types=1);

namespace Spectra\Support\Scoring;

use InvalidArgumentException;
use Spectra\Enums\ScoreType;
use Spectra\Support\Value;

/**
 * A score as the config describes it: its name, its type, and the range or
 * options a value must fit. Review queues and judges both define theirs this
 * way, and check a reviewer's or a model's value against it before it is saved.
 */
readonly class ScoreDefinition
{
    /**
     * Create a new score definition instance.
     *
     * @param  list<string>  $options
     */
    public function __construct(
        public string $name,
        public ScoreType $type,
        public ?float $min = null,
        public ?float $max = null,
        public array $options = [],
    ) {}

    /**
     * Build a definition from its config entry, failing loudly on a typo.
     *
     * @param  mixed  $definition  The type, or an array with the type and its range or options
     * @param  string  $owner  What the score belongs to, for the error message
     */
    public static function fromConfig(int|string $name, mixed $definition, string $owner): self
    {
        $definition = is_string($definition) ? ['type' => $definition] : (array) $definition;
        $type = ScoreType::tryFrom(Value::string($definition['type'] ?? ''));

        // A config name is checked as written: filled() would also turn away a whitespace-only name.
        throw_unless(is_string($name) && $name !== '', InvalidArgumentException::class, "The scores of the {$owner} need names as keys.");
        throw_if($type === null, InvalidArgumentException::class, "The score [{$name}] of the {$owner} needs a type: boolean, numeric or categorical.");
        throw_if($type === ScoreType::Categorical && blank($definition['options'] ?? null), InvalidArgumentException::class, "The categorical score [{$name}] of the {$owner} needs options.");

        return new self(
            name: $name,
            type: $type,
            min: isset($definition['min']) && is_numeric($definition['min']) ? (float) $definition['min'] : null,
            max: isset($definition['max']) && is_numeric($definition['max']) ? (float) $definition['max'] : null,
            options: array_values(array_map(Value::string(...), (array) ($definition['options'] ?? []))),
        );
    }

    /**
     * Check a value against the definition, and return it as Spectra::score() takes it.
     */
    public function parse(mixed $value): bool|float|string
    {
        return match ($this->type) {
            ScoreType::Boolean => $this->parseBoolean($value),
            ScoreType::Numeric => $this->parseNumber($value),
            ScoreType::Categorical => $this->parseOption($value),
        };
    }

    /**
     * Get the definition as the dashboard reads it.
     *
     * @return array{name: string, type: string, min: float|null, max: float|null, options: list<string>}
     */
    public function toArray(): array
    {
        return ['name' => $this->name, 'type' => $this->type->value, 'min' => $this->min, 'max' => $this->max, 'options' => $this->options];
    }

    /**
     * Parse the value as yes or no.
     */
    protected function parseBoolean(mixed $value): bool
    {
        $boolean = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        throw_if($boolean === null, InvalidArgumentException::class, "The score [{$this->name}] takes yes or no.");

        return $boolean;
    }

    /**
     * Parse the value as a number within the score's range.
     */
    protected function parseNumber(mixed $value): float
    {
        throw_unless(is_numeric($value), InvalidArgumentException::class, "The score [{$this->name}] takes a number.");

        $number = (float) $value;
        throw_if($this->min !== null && $number < $this->min, InvalidArgumentException::class, "The score [{$this->name}] is at least {$this->min}.");
        throw_if($this->max !== null && $number > $this->max, InvalidArgumentException::class, "The score [{$this->name}] is at most {$this->max}.");

        return $number;
    }

    /**
     * Check that the value is one of the score's options.
     */
    protected function parseOption(mixed $value): string
    {
        throw_unless(is_string($value) && in_array($value, $this->options, strict: true), InvalidArgumentException::class, "The score [{$this->name}] takes one of: ".implode(', ', $this->options).'.');

        return $value;
    }
}

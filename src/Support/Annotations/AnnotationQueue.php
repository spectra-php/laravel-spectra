<?php

declare(strict_types=1);

namespace Spectra\Support\Annotations;

use Illuminate\Support\Str;
use InvalidArgumentException;
use Spectra\Support\Scoring\ScoreDefinition;
use Spectra\Support\Tracking\CallFilter;
use Spectra\Support\Value;

/**
 * One queue from `spectra.annotations.queues`: the scores its reviewers
 * give, and which traces it samples as they are recorded.
 */
readonly class AnnotationQueue
{
    /**
     * Create a new annotation queue instance.
     *
     * @param  list<ScoreDefinition>  $scores
     * @param  CallFilter  $calls  The calls whose traces are sampled
     */
    public function __construct(
        public string $name,
        public ?string $description,
        public array $scores,
        public CallFilter $calls,
    ) {}

    /**
     * Build a queue from its config entry, failing loudly on a typo.
     *
     * @param  array<string, mixed>  $config
     */
    public static function fromConfig(string $name, array $config): self
    {
        $owner = "Spectra annotation queue [{$name}]";

        throw_if(Str::length($name) > 100, InvalidArgumentException::class, "The {$owner} needs a name of at most 100 characters.");

        $scores = [];

        foreach ((array) ($config['scores'] ?? []) as $score => $definition) {
            $scores[] = ScoreDefinition::fromConfig($score, $definition, $owner);
        }

        throw_if($scores === [], InvalidArgumentException::class, "The {$owner} needs at least one score.");

        return new self(
            name: $name,
            description: isset($config['description']) ? Value::string($config['description']) : null,
            scores: $scores,
            calls: CallFilter::fromConfig($name, $config, $owner),
        );
    }

    /**
     * Check a reviewer's values against the queue's scores, and return them
     * as Spectra::score() takes them. Empty values are left out.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, bool|float|string>
     */
    public function validate(array $values): array
    {
        $scores = [];

        foreach ($this->scores as $score) {
            $value = $values[$score->name] ?? null;

            // Reviewer input before validation: only a missing or empty value is left out,
            // so whitespace or an empty list still reaches the score's own check.
            if ($value === null || $value === '') {
                continue;
            }

            $scores[$score->name] = $score->parse($value);
        }

        return $scores;
    }
}

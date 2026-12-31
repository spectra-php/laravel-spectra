<?php

declare(strict_types=1);

namespace Spectra\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Attributes\UseModel;
use Illuminate\Database\Eloquent\Factories\Factory;
use Spectra\Enums\EvalRunStatus;
use Spectra\Models\SpectraEvalRun;

/**
 * Builds SpectraEvalRun rows for tests: a completed run over one example.
 *
 * @extends Factory<SpectraEvalRun>
 */
#[UseModel(class: SpectraEvalRun::class)]
class SpectraEvalRunFactory extends Factory
{
    /**
     * Get the default column values.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'evaluation' => 'answers',
            'dataset' => fake()->slug(3),
            'status' => EvalRunStatus::Completed,
            'example_count' => 1,
            'error_count' => 0,
            'started_at' => now(),
            'finished_at' => now(),
        ];
    }
}

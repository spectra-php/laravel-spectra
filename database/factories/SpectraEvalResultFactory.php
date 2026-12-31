<?php

declare(strict_types=1);

namespace Spectra\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Attributes\UseModel;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Spectra\Models\SpectraEvalResult;
use Spectra\Models\SpectraEvalRun;

/**
 * Builds SpectraEvalResult rows for tests: an answer without an error, in a run of its own.
 *
 * @extends Factory<SpectraEvalResult>
 */
#[UseModel(class: SpectraEvalResult::class)]
class SpectraEvalResultFactory extends Factory
{
    /**
     * Get the default column values.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'run_id' => SpectraEvalRun::factory(),
            'trace_id' => (string) Str::uuid(),
            'input' => fake()->sentence(),
            'expected' => 'yes',
            'output' => 'yes',
            'scores' => ['exact_match' => true],
            'latency_ms' => 250,
            'created_at' => now(),
        ];
    }
}

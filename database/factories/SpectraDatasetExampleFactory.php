<?php

declare(strict_types=1);

namespace Spectra\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Attributes\UseModel;
use Illuminate\Database\Eloquent\Factories\Factory;
use Spectra\Models\SpectraDataset;
use Spectra\Models\SpectraDatasetExample;

/**
 * Builds SpectraDatasetExample rows for tests: a text example in a dataset of its own.
 *
 * @extends Factory<SpectraDatasetExample>
 */
#[UseModel(class: SpectraDatasetExample::class)]
class SpectraDatasetExampleFactory extends Factory
{
    /**
     * Get the default column values.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'dataset_id' => SpectraDataset::factory(),
            'input' => fake()->sentence(),
            'expected' => fake()->word(),
        ];
    }
}

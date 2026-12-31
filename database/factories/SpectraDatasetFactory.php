<?php

declare(strict_types=1);

namespace Spectra\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Attributes\UseModel;
use Illuminate\Database\Eloquent\Factories\Factory;
use Spectra\Models\SpectraDataset;

/**
 * Builds SpectraDataset rows for tests: an empty dataset.
 *
 * @extends Factory<SpectraDataset>
 */
#[UseModel(class: SpectraDataset::class)]
class SpectraDatasetFactory extends Factory
{
    /**
     * Get the default column values.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->unique()->slug(3),
        ];
    }
}

<?php

declare(strict_types=1);

namespace Spectra\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Attributes\UseModel;
use Illuminate\Database\Eloquent\Factories\Factory;
use Spectra\Models\SpectraTag;

/**
 * Builds SpectraTag rows for tests: a tag with a unique name.
 *
 * @extends Factory<SpectraTag>
 */
#[UseModel(class: SpectraTag::class)]
class SpectraTagFactory extends Factory
{
    /**
     * Get the default column values.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->unique()->slug(2),
        ];
    }
}

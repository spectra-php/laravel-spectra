<?php

declare(strict_types=1);

namespace Spectra\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Attributes\UseModel;
use Illuminate\Database\Eloquent\Factories\Factory;
use Spectra\Models\SpectraDashboard;

/**
 * Builds SpectraDashboard rows for tests: an active dashboard with the stats widget.
 *
 * @extends Factory<SpectraDashboard>
 */
#[UseModel(class: SpectraDashboard::class)]
class SpectraDashboardFactory extends Factory
{
    /**
     * Get the default column values.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->words(2, asText: true),
            'trackable_type' => 'user',
            'trackable_id' => (string) fake()->unique()->randomNumber(5),
            'widgets' => [['type' => 'stats', 'size' => 'full']],
            'is_active' => true,
        ];
    }
}

<?php

declare(strict_types=1);

namespace Spectra\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Attributes\UseModel;
use Illuminate\Database\Eloquent\Factories\Factory;
use Spectra\Models\SpectraBudget;

/**
 * Builds SpectraBudget rows for tests: an active hard limit of $10 a day.
 *
 * @extends Factory<SpectraBudget>
 */
#[UseModel(class: SpectraBudget::class)]
class SpectraBudgetFactory extends Factory
{
    /**
     * Get the default column values.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'budgetable_type' => 'user',
            'budgetable_id' => (string) fake()->unique()->randomNumber(5),
            'daily_limit' => 1000,
            'hard_limit' => true,
            'is_active' => true,
        ];
    }
}

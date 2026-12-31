<?php

declare(strict_types=1);

namespace Spectra\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Attributes\UseModel;
use Illuminate\Database\Eloquent\Factories\Factory;
use Spectra\Enums\ModelType;
use Spectra\Models\SpectraDailyStat;

/**
 * Builds SpectraDailyStat rows for tests: one successful text request made today, in the global row.
 *
 * @extends Factory<SpectraDailyStat>
 */
#[UseModel(class: SpectraDailyStat::class)]
class SpectraDailyStatFactory extends Factory
{
    /**
     * Get the default column values.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'date' => today(),
            'provider' => 'openai',
            'model' => fake()->unique()->slug(2),
            'model_type' => ModelType::Text->value,
            'request_count' => 1,
            'successful_count' => 1,
            'prompt_tokens' => 100,
            'completion_tokens' => 50,
            'total_tokens' => 150,
        ];
    }
}

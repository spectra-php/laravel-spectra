<?php

declare(strict_types=1);

namespace Spectra\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Attributes\UseModel;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Spectra\Enums\ScoreSource;
use Spectra\Enums\ScoreType;
use Spectra\Models\SpectraScore;

/**
 * Builds SpectraScore rows for tests: a user's thumbs-up on a trace.
 *
 * @extends Factory<SpectraScore>
 */
#[UseModel(class: SpectraScore::class)]
class SpectraScoreFactory extends Factory
{
    /**
     * Get the default column values.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => 'helpful',
            'type' => ScoreType::Boolean,
            'value' => 1.0,
            'source' => ScoreSource::User,
            'trace_id' => (string) Str::uuid(),
        ];
    }
}

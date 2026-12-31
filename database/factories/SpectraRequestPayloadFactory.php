<?php

declare(strict_types=1);

namespace Spectra\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Attributes\UseModel;
use Illuminate\Database\Eloquent\Factories\Factory;
use Spectra\Models\SpectraRequest;
use Spectra\Models\SpectraRequestPayload;

/**
 * Builds SpectraRequestPayload rows for tests: the bodies of a request of its own.
 *
 * @extends Factory<SpectraRequestPayload>
 */
#[UseModel(class: SpectraRequestPayload::class)]
class SpectraRequestPayloadFactory extends Factory
{
    /**
     * Get the default column values.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'request_id' => SpectraRequest::factory(),
            'request' => json_encode(['prompt' => 'test'], JSON_THROW_ON_ERROR),
            'response' => json_encode(['text' => 'test'], JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ];
    }
}

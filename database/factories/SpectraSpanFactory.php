<?php

declare(strict_types=1);

namespace Spectra\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Attributes\UseModel;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Spectra\Enums\SpanKind;
use Spectra\Enums\SpanStatus;
use Spectra\Models\SpectraSpan;

/**
 * Builds SpectraSpan rows for tests: a finished root span of 250 ms.
 *
 * @extends Factory<SpectraSpan>
 */
#[UseModel(class: SpectraSpan::class)]
class SpectraSpanFactory extends Factory
{
    /**
     * Get the default column values.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'trace_id' => (string) Str::uuid(),
            'span_id' => Str::lower(Str::random(16)),
            'name' => 'span',
            'kind' => SpanKind::Span,
            'started_at' => now()->subMilliseconds(250),
            'ended_at' => now(),
            'duration_ms' => 250,
            'status' => SpanStatus::Ok,
        ];
    }
}

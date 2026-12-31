<?php

declare(strict_types=1);

namespace Spectra\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Attributes\UseModel;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Spectra\Enums\AnnotationStatus;
use Spectra\Models\SpectraAnnotationItem;

/**
 * Builds SpectraAnnotationItem rows for tests: a trace waiting in the `default` review queue.
 *
 * @extends Factory<SpectraAnnotationItem>
 */
#[UseModel(class: SpectraAnnotationItem::class)]
class SpectraAnnotationItemFactory extends Factory
{
    /**
     * Get the default column values.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'queue' => 'default',
            'trace_id' => (string) Str::uuid(),
            'status' => AnnotationStatus::Pending,
        ];
    }
}

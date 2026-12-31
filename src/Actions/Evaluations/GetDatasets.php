<?php

declare(strict_types=1);

namespace Spectra\Actions\Evaluations;

use Illuminate\Support\Facades\Schema;
use Spectra\Models\SpectraDataset;

/**
 * The Datasets screen: every dataset with its number of examples.
 */
class GetDatasets
{
    /**
     * Get the datasets, by name.
     *
     * @return array<int, array<string, mixed>>
     */
    public function __invoke(): array
    {
        return SpectraDataset::query()->withCount('examples')->orderBy('name')->get()->map(fn (SpectraDataset $dataset): array => [
            'id' => $dataset->id,
            'name' => $dataset->name,
            'description' => $dataset->description,
            'example_count' => $dataset->examples_count ?? 0,
            'updated_at' => $dataset->updated_at?->toIso8601String(),
        ])->all();
    }

    /**
     * Determine if the evaluation migration, which adds the dataset tables, has run.
     */
    public function migrated(): bool
    {
        $dataset = new SpectraDataset;

        return rescue(fn () => Schema::connection($dataset->getConnectionName())->hasTable($dataset->getTable()), rescue: false, report: false);
    }
}

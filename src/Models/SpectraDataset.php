<?php

declare(strict_types=1);

namespace Spectra\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Guarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spectra\Database\Factories\SpectraDatasetFactory;
use Spectra\Support\Value;

/**
 * A named set of examples to run AI code on: inputs, and the outputs
 * expected for them. Filled with Spectra::dataset(), from a call's page, or
 * typed on the dataset's page.
 *
 * @property string $id
 * @property string $name
 * @property string|null $description
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read int|null $examples_count
 */
#[Guarded(['id'])]
#[UseFactory(factoryClass: SpectraDatasetFactory::class)]
class SpectraDataset extends Model
{
    /** @use HasFactory<SpectraDatasetFactory> */
    use HasFactory;

    use HasUuids;

    /**
     * Get the database connection Spectra's tables live on.
     */
    public function getConnectionName(): ?string
    {
        return Value::stringOrNull(config('spectra.storage.connection'));
    }

    /**
     * Get the dataset's examples.
     *
     * @return HasMany<SpectraDatasetExample, $this>
     */
    public function examples(): HasMany
    {
        return $this->hasMany(SpectraDatasetExample::class, 'dataset_id');
    }
}

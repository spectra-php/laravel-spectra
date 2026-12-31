<?php

declare(strict_types=1);

namespace Spectra\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Guarded;
use Illuminate\Database\Eloquent\Attributes\Touches;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spectra\Database\Factories\SpectraDatasetExampleFactory;
use Spectra\Support\Value;

/**
 * One example of a dataset: the input an evaluation runs the AI code on,
 * the output expected (when there is one), and any metadata.
 *
 * @property string $id
 * @property string $dataset_id
 * @property mixed $input
 * @property mixed $expected
 * @property array<string, mixed>|null $metadata
 * @property string|null $source_request_id
 * @property CarbonInterface|null $created_at
 */
#[Guarded(['id'])]
#[Touches(['dataset'])]
#[UseFactory(factoryClass: SpectraDatasetExampleFactory::class)]
class SpectraDatasetExample extends Model
{
    /** @use HasFactory<SpectraDatasetExampleFactory> */
    use HasFactory;

    use HasUuids;

    public const UPDATED_AT = null;

    /**
     * Get the attributes that should be cast.
     */
    protected function casts(): array
    {
        return [
            'input' => 'array',
            'expected' => 'array',
            'metadata' => 'array',
            'created_at' => 'datetime',
        ];
    }

    /**
     * Get the database connection Spectra's tables live on.
     */
    public function getConnectionName(): ?string
    {
        return Value::stringOrNull(config('spectra.storage.connection'));
    }

    /**
     * Get the dataset the example belongs to.
     *
     * @return BelongsTo<SpectraDataset, $this>
     */
    public function dataset(): BelongsTo
    {
        return $this->belongsTo(SpectraDataset::class, 'dataset_id');
    }
}

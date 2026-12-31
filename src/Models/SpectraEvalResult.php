<?php

declare(strict_types=1);

namespace Spectra\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Guarded;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\WithoutTimestamps;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Spectra\Database\Factories\SpectraEvalResultFactory;
use Spectra\Support\Casts\PreciseDateTime;
use Spectra\Support\Value;

/**
 * What one run of an evaluation did with one example: the input and the
 * expected output as they were then, the output, each scorer's value, and
 * the trace the AI calls ran in.
 *
 * @property string $id
 * @property string $run_id
 * @property string|null $example_id
 * @property string $trace_id
 * @property mixed $input
 * @property mixed $expected
 * @property mixed $output
 * @property array<string, bool|int|float|string|null>|null $scores
 * @property string|null $error
 * @property int $latency_ms
 * @property CarbonInterface|null $created_at
 */
#[Guarded(['id'])]
#[WithoutTimestamps]
#[UseFactory(factoryClass: SpectraEvalResultFactory::class)]
class SpectraEvalResult extends Model
{
    /** @use HasFactory<SpectraEvalResultFactory> */
    use HasFactory;

    use HasUuids;

    /**
     * Get the attributes that should be cast.
     */
    protected function casts(): array
    {
        return [
            'input' => 'array',
            'expected' => 'array',
            'output' => 'array',
            'scores' => 'array',
            'latency_ms' => 'integer',
            'created_at' => PreciseDateTime::class,
        ];
    }

    /**
     * Get the database connection Spectra's tables live on.
     */
    public function getConnectionName(): ?string
    {
        return Value::stringOrNull(config('spectra.storage.connection'));
    }
}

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
use Spectra\Database\Factories\SpectraSpanFactory;
use Spectra\Enums\SpanKind;
use Spectra\Enums\SpanStatus;
use Spectra\Support\Casts\PreciseDateTime;
use Spectra\Support\Value;

/**
 * One step of a trace that is not an AI call: a block of code the app wraps
 * in Spectra::span(), or the request, job or command a trace ran in. AI
 * calls name their span in `parent_span_id`, so a trace is a tree.
 *
 * Spans are never billed and never counted as requests.
 *
 * @property string $id
 * @property string $trace_id
 * @property string $span_id
 * @property string|null $parent_span_id
 * @property string $name
 * @property SpanKind $kind
 * @property string|null $origin
 * @property CarbonInterface $started_at
 * @property CarbonInterface $ended_at
 * @property int $duration_ms
 * @property SpanStatus $status
 * @property string|null $error_type
 * @property string|null $error_message
 * @property array<string, mixed>|null $attributes
 */
#[Guarded(['id'])]
#[WithoutTimestamps]
#[UseFactory(factoryClass: SpectraSpanFactory::class)]
class SpectraSpan extends Model
{
    /** @use HasFactory<SpectraSpanFactory> */
    use HasFactory;

    use HasUuids;

    /**
     * Get the attributes that should be cast.
     */
    protected function casts(): array
    {
        return [
            'started_at' => PreciseDateTime::class,
            'ended_at' => PreciseDateTime::class,
            'duration_ms' => 'integer',
            'attributes' => 'array',
            'kind' => SpanKind::class,
            'status' => SpanStatus::class,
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
     * Determine if the span ended with an error.
     */
    public function isFailed(): bool
    {
        return $this->status === SpanStatus::Error;
    }
}

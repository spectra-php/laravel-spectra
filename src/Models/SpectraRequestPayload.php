<?php

declare(strict_types=1);

namespace Spectra\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Attributes\WithoutIncrementing;
use Illuminate\Database\Eloquent\Attributes\WithoutTimestamps;
use Illuminate\Database\Eloquent\Model;
use Spectra\Support\Value;

/**
 * The request and response bodies of one tracked call, apart from its row in
 * spectra_requests so that row stays small. SpectraRequest reads them on its
 * `request` and `response` attributes.
 *
 * @property string $request_id
 * @property string|null $request
 * @property string|null $response
 * @property CarbonInterface|null $created_at
 */
#[Table(key: 'request_id', keyType: 'string')]
#[Unguarded]
#[WithoutIncrementing]
#[WithoutTimestamps]
class SpectraRequestPayload extends Model
{
    /**
     * Get the attributes that should be cast.
     */
    protected function casts(): array
    {
        return [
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
}

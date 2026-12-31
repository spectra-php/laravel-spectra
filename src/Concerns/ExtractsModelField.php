<?php

declare(strict_types=1);

namespace Spectra\Concerns;

use Spectra\Support\Value;

/**
 * Extracts the model name from a response's top-level `model` field — the
 * convention used by OpenAI-compatible APIs and most other providers.
 */
trait ExtractsModelField
{
    /**
     * Get the model name from the response's top-level `model` field.
     *
     * @param  array<string, mixed>  $response
     */
    public function extractModelFromResponse(array $response): ?string
    {
        return filled($response['model'] ?? null) ? Value::stringOrNull($response['model']) : null;
    }
}

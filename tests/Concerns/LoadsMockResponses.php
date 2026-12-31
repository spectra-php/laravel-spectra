<?php

declare(strict_types=1);

namespace Spectra\Tests\Concerns;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/**
 * Loads a recorded provider response from tests/responses, so tests track
 * real payloads instead of hand-typed ones.
 */
trait LoadsMockResponses
{
    /**
     * Load a mock response fixture from tests/responses/.
     *
     * @param  string  $path  Relative path (e.g., 'openai/completion.json')
     * @return array<int|string, mixed>
     */
    protected function loadMockResponse(string $path): array
    {
        $fullPath = __DIR__.'/../responses/'.$path;

        if (Str::endsWith($path, '.jsonl')) {
            return File::lines($fullPath)
                ->reject(fn (string $line): bool => $line === '')
                ->map(fn (string $line): mixed => json_decode($line, associative: true, depth: 512, flags: JSON_THROW_ON_ERROR))
                ->values()
                ->all();
        }

        return json_decode(File::get($fullPath), associative: true, depth: 512, flags: JSON_THROW_ON_ERROR);
    }
}

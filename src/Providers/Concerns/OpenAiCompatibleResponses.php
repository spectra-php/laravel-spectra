<?php

declare(strict_types=1);

namespace Spectra\Providers\Concerns;

use Spectra\Support\Value;

/**
 * Reads the body of an OpenAI-compatible Responses API answer
 * (`object: response`): its text and its status. Usage differs per provider,
 * so each handler reads its own.
 */
trait OpenAiCompatibleResponses
{
    /**
     * Get the `output_text` content of every output item, one per line.
     *
     * @param  array<string, mixed>  $response
     */
    public function extractResponse(array $response): ?string
    {
        $texts = [];

        foreach (is_array($response['output'] ?? null) ? $response['output'] : [] as $item) {
            foreach (Value::array(Value::get($item, 'content')) as $content) {
                $text = Value::stringOrNull(Value::get($content, 'text'));

                if (Value::get($content, 'type') === 'output_text' && filled($text)) {
                    $texts[] = $text;
                }
            }
        }

        return $texts !== [] ? implode("\n", $texts) : null;
    }

    /**
     * Get the response's status as the finish reason.
     *
     * @param  array<string, mixed>  $response
     */
    public function extractFinishReason(array $response): ?string
    {
        return is_string($response['status'] ?? null) ? $response['status'] : null;
    }

    /**
     * Determine if the body is a Responses API response.
     *
     * @param  array<string, mixed>  $data
     */
    public function matchesResponse(array $data): bool
    {
        return ($data['object'] ?? null) === 'response';
    }
}

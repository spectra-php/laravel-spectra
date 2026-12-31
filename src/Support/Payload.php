<?php

declare(strict_types=1);

namespace Spectra\Support;

use JsonException;

/**
 * Reads provider payloads: SDK objects as arrays, usage under any of its
 * common names, and numbers.
 *
 * A usage field can be missing, a numeric string or, when a provider changes
 * its shape, an array or a word. A plain cast gets those wrong in ways that
 * reach the bill: `(int) [1]` is 1 and `(int) 'n/a'` is 0 only by luck. Under
 * `strict_types` the value must be cast before it reaches a typed property,
 * so every payload number goes through here and anything that isn't numeric
 * becomes the default.
 */
class Payload
{
    /**
     * Get a response or stream chunk as an array: an array as it is, an SDK
     * object through its toArray(), any other object through JSON. Anything
     * else, and an object JSON can't hold, is an empty array.
     *
     * @return array<string, mixed>
     */
    public static function toArray(mixed $value): array
    {
        if (is_object($value)) {
            $value = method_exists($value, 'toArray') ? $value->toArray() : self::decodeObject($value);
        }

        return Value::map($value);
    }

    /**
     * Get token counts from a usage object in the OpenAI or the Anthropic
     * naming, for a response no handler reads.
     *
     * @return array{prompt_tokens: int, completion_tokens: int, cached_tokens: int, reasoning_tokens: int}
     */
    public static function usage(mixed $usage): array
    {
        $usage = is_array($usage) ? $usage : [];

        return [
            'prompt_tokens' => self::int($usage['prompt_tokens'] ?? $usage['input_tokens'] ?? null),
            'completion_tokens' => self::int($usage['completion_tokens'] ?? $usage['output_tokens'] ?? null),
            'cached_tokens' => self::int(Value::get($usage, 'prompt_tokens_details', 'cached_tokens')
                ?? Value::get($usage, 'input_tokens_details', 'cached_tokens')
                ?? $usage['cached_tokens']
                ?? null),
            'reasoning_tokens' => self::int(Value::get($usage, 'completion_tokens_details', 'reasoning_tokens')
                ?? Value::get($usage, 'output_tokens_details', 'reasoning_tokens')
                ?? null),
        ];
    }

    /**
     * Get a payload value as an integer, or the default when it is not numeric.
     */
    public static function int(mixed $value, int $default = 0): int
    {
        return is_numeric($value) ? (int) $value : $default;
    }

    /**
     * Get a payload value as a float, or the default when it is not numeric.
     */
    public static function float(mixed $value, float $default = 0.0): float
    {
        return is_numeric($value) ? (float) $value : $default;
    }

    /**
     * Convert a plain object to an array through JSON.
     */
    private static function decodeObject(object $value): mixed
    {
        try {
            return json_decode(json_encode($value, JSON_THROW_ON_ERROR), associative: true, depth: 512, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return [];
        }
    }
}

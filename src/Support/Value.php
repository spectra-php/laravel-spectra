<?php

declare(strict_types=1);

namespace Spectra\Support;

use Stringable;

use function Illuminate\Support\enum_value;

/**
 * Gives a value of unknown type its type. Provider responses, request
 * bodies, config values and raw query columns arrive untyped, and this is
 * where they get one, once, at the point they enter the package.
 *
 * A scalar is cast as PHP casts it (`'12'` is 12, `true` is 1). Anything
 * that has no sensible cast (an array where a number was expected, an
 * object) gives the default instead of a warning or a wrong number.
 *
 * A number in a provider payload goes through Payload instead, which is
 * stricter: there, anything that isn't numeric gives the default.
 *
 * An enum stands for its value, as it does wherever Laravel takes a name:
 * config may name a queue, a disk or a connection with one.
 */
final class Value
{
    /**
     * Read a nested key without failing when a level is missing or isn't an
     * array. Each key is one level, so a key may contain a dot.
     */
    public static function get(mixed $target, int|string ...$keys): mixed
    {
        foreach ($keys as $key) {
            if (! is_array($target) || ! array_key_exists($key, $target)) {
                return null;
            }

            $target = $target[$key];
        }

        return $target;
    }

    /**
     * Get the value as an integer.
     */
    public static function int(mixed $value, int $default = 0): int
    {
        $value = enum_value($value);

        return is_scalar($value) ? (int) $value : $default;
    }

    /**
     * Get the value as an integer, or null when there is none.
     */
    public static function intOrNull(mixed $value): ?int
    {
        $value = enum_value($value);

        return is_scalar($value) ? (int) $value : null;
    }

    /**
     * Get the value as a float.
     */
    public static function float(mixed $value, float $default = 0.0): float
    {
        return is_scalar($value) ? (float) $value : $default;
    }

    /**
     * Get the value as a float, or null when there is none.
     */
    public static function floatOrNull(mixed $value): ?float
    {
        return is_scalar($value) ? (float) $value : null;
    }

    /**
     * Get the value as a string.
     */
    public static function string(mixed $value, string $default = ''): string
    {
        $value = enum_value($value);

        return is_scalar($value) || $value instanceof Stringable ? (string) $value : $default;
    }

    /**
     * Get the value as a string, or null when there is none.
     */
    public static function stringOrNull(mixed $value): ?string
    {
        $value = enum_value($value);

        return is_scalar($value) || $value instanceof Stringable ? (string) $value : null;
    }

    /**
     * Get the value as an array: itself, or an empty one when it isn't an array.
     *
     * @return array<array-key, mixed>
     */
    public static function array(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }

    /**
     * Get the value as an array keyed by name, the shape of a decoded JSON
     * object: itself, or an empty one when it isn't an array.
     *
     * @return array<string, mixed>
     */
    public static function map(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        /** @var array<string, mixed> $value A JSON object's keys are its property names. */
        return $value;
    }

    /**
     * Get the value as a list, the shape of a decoded JSON array: its values
     * in order, or an empty list when it isn't an array.
     *
     * @return list<mixed>
     */
    public static function list(mixed $value): array
    {
        return is_array($value) ? array_values($value) : [];
    }

    /**
     * Get the value as a list of the arrays in it, the shape of a decoded
     * JSON array of objects. Items that aren't arrays are left out.
     *
     * @return list<array<string, mixed>>
     */
    public static function maps(mixed $value): array
    {
        $maps = [];

        foreach (self::array($value) as $item) {
            if (is_array($item)) {
                $maps[] = self::map($item);
            }
        }

        return $maps;
    }
}

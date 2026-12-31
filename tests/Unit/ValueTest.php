<?php

declare(strict_types=1);

use Spectra\Enums\ModelType;
use Spectra\Enums\PricingTier;
use Spectra\Support\Value;

/**
 * Value gives untyped input (provider JSON, config, raw query columns) its
 * type: scalars are cast as PHP casts them, anything else gives the default.
 */
it('casts scalars to numbers as PHP does and gives the default for anything else', function (mixed $value, int $int, float $float): void {
    expect(Value::int($value))->toBe($int)
        ->and(Value::float($value))->toBe($float);
})->with([
    'an integer' => [12, 12, 12.0],
    'a float' => [1.9, 1, 1.9],
    'a numeric string' => ['12.5', 12, 12.5],
    'a string that is not a number' => ['abc', 0, 0.0],
    'true' => [true, 1, 1.0],
    'null' => [null, 0, 0.0],
    'an array' => [[5], 0, 0.0],
    'an object' => [new stdClass, 0, 0.0],
]);

it('uses the default it is given when there is no number', function (): void {
    expect(Value::int(value: null, default: 7))->toBe(7)
        ->and(Value::float(['x'], 1.5))->toBe(1.5)
        ->and(Value::string(value: null, default: 'none'))->toBe('none');
});

it('casts scalars and stringable objects to strings', function (): void {
    $stringable = new class implements Stringable
    {
        public function __toString(): string
        {
            return 'as text';
        }
    };

    expect(Value::string(42))->toBe('42')
        ->and(Value::string(value: false))->toBe('')
        ->and(Value::string($stringable))->toBe('as text')
        ->and(Value::string(['a']))->toBe('')
        ->and(Value::stringOrNull('gpt-5.2'))->toBe('gpt-5.2')
        ->and(Value::stringOrNull(value: null))->toBeNull()
        ->and(Value::stringOrNull(['a']))->toBeNull();
});

it('reads an enum as its value, the way Laravel takes one for a queue or a disk', function (): void {
    expect(Value::string(PricingTier::Batch))->toBe('batch')
        ->and(Value::stringOrNull(PricingTier::Batch))->toBe('batch')
        ->and(Value::stringOrNull(ModelType::Text))->toBe(ModelType::Text->value);
});

it('keeps a missing number apart from zero', function (): void {
    expect(Value::intOrNull('0'))->toBe(0)
        ->and(Value::intOrNull(value: null))->toBeNull()
        ->and(Value::floatOrNull('1.5'))->toBe(1.5)
        ->and(Value::floatOrNull([]))->toBeNull();
});

it('reads a nested key, one level per key, and gives null when a level is missing', function (): void {
    $data = ['usage' => ['prompt_tokens' => 10, 'by_model' => ['gpt-4.1' => 3]], 'model' => 'gpt-4.1'];

    expect(Value::get($data, 'usage', 'prompt_tokens'))->toBe(10)
        ->and(Value::get($data, 'usage', 'by_model', 'gpt-4.1'))->toBe(3)
        ->and(Value::get($data, 'usage', 'missing', 'deeper'))->toBeNull()
        ->and(Value::get($data, 'model', 'not-an-array'))->toBeNull()
        ->and(Value::get('not an array', 'key'))->toBeNull()
        ->and(Value::get($data))->toBe($data);
});

it('gives an empty array for anything that is not one', function (): void {
    expect(Value::array(['a' => 1]))->toBe(['a' => 1])
        ->and(Value::array('text'))->toBe([])
        ->and(Value::map(['a' => 1]))->toBe(['a' => 1])
        ->and(Value::map(value: null))->toBe([])
        ->and(Value::list([3 => 'a', 7 => 'b']))->toBe(['a', 'b'])
        ->and(Value::list(5))->toBe([])
        ->and(Value::maps([['id' => 1], 'text', ['id' => 2]]))->toBe([['id' => 1], ['id' => 2]])
        ->and(Value::maps(value: null))->toBe([]);
});

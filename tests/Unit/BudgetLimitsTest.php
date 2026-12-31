<?php

declare(strict_types=1);

use Spectra\Models\SpectraBudget;

/**
 * A spend limit is stored in whole cents and read back in dollars.
 */
it('stores a spend limit in whole cents, rounded up', function (mixed $given, ?int $stored): void {
    $budget = new SpectraBudget(['daily_limit' => $given]);

    expect($budget->daily_limit)->toBe($stored);
})->with([
    'a fraction of a cent' => [1000.2, 1001],
    'a numeric string' => ['250', 250],
    'a negative amount' => [-5, 0],
    'an empty string' => ['', null],
    'no limit' => [null, null],
]);

it('rounds every spend limit, and reads each one in dollars', function (string $limit): void {
    $budget = new SpectraBudget([$limit => 1249.5]);

    expect($budget->getAttribute($limit))->toBe(1250)
        ->and($budget->getAttribute("{$limit}_in_dollars"))->toBe(12.5);
})->with(['daily_limit', 'weekly_limit', 'monthly_limit', 'total_limit']);

it('reads a missing spend limit as no dollars at all', function (): void {
    expect((new SpectraBudget)->daily_limit_in_dollars)->toBeNull();
});

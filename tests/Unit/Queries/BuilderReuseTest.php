<?php

declare(strict_types=1);

use Spectra\Models\SpectraRequest;
use Spectra\Support\Query\CostQueryBuilder;
use Spectra\Support\Query\UsageQueryBuilder;

/**
 * One `Spectra::costs()` or `Spectra::usage()` builder can be read more than
 * once: a breakdown leaves its select, grouping and date window off the
 * query, so what is read next still covers every matching request.
 */
beforeEach(function (): void {
    SpectraRequest::factory()->withCost(20)->withTokens(100, 50)->create(['provider' => 'openai', 'model' => 'gpt-4o']);
    SpectraRequest::factory()->withCost(1)->withTokens(10, 5)->create(['provider' => 'anthropic', 'model' => 'claude-sonnet-4-5']);
    SpectraRequest::factory()->withCost(4)->withTokens(1, 1)->create(['provider' => 'openai', 'model' => 'gpt-4o', 'created_at' => now()->subYears(2)]);
});

it('totals every matching cost after a breakdown was read from the same builder', function (string $read): void {
    $costs = new CostQueryBuilder;

    $costs->{$read}();

    expect($costs->totalCents())->toEqualWithDelta(25.0, 1e-9)
        ->and($costs->breakdown()->requestCount)->toBe(3);
})->with(['breakdown', 'byProvider', 'byModel', 'daily', 'monthly', 'topSpenders']);

it('counts every matching request after a breakdown was read from the same builder', function (string $read): void {
    $usage = new UsageQueryBuilder;

    $usage->{$read}();

    expect($usage->stats()->requestCount)->toBe(3)
        ->and($usage->totalTokens())->toBe(167)
        ->and($usage->totalCostCents())->toEqualWithDelta(25.0, 1e-9);
})->with(['stats', 'byProvider', 'byModel', 'dailyUsage']);

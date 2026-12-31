<?php

declare(strict_types=1);

use Spectra\Facades\Spectra;
use Spectra\Models\SpectraRequest;

/**
 * Anthropic responses recorded through Spectra::track(), where the handler
 * is picked by the response shape.
 */
it('records a tracked anthropic message with its model, tokens and cost', function (): void {
    $response = $this->loadMockResponse('claude/message.json');

    Spectra::track('anthropic', 'claude-sonnet-4-5-20250929', fn () => $response);

    $record = SpectraRequest::query()->sole();

    // Sonnet 4.5 standard (in 300, out 1500): (21×300 + 305×1500) / 1M = 0.4638¢
    expect($record->provider)->toBe('anthropic')
        ->and($record->model)->toBe('Claude Sonnet 4.5')
        ->and($record->model_type)->toBe('text')
        ->and($record->prompt_tokens)->toBe(21)
        ->and($record->completion_tokens)->toBe(305)
        ->and($record->finish_reason)->toBe('end_turn')
        ->and((float) $record->total_cost_in_cents)->toEqualWithDelta(0.4638, 1e-9);
});

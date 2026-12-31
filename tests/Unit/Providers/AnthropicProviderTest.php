<?php

declare(strict_types=1);

use Spectra\Providers\Anthropic\Anthropic;
use Spectra\Providers\Anthropic\Handlers\MessageHandler;

/**
 * The Anthropic provider: what it reads from the API's content blocks and
 * from the flat-content shape SDKs return, the pricing tier it takes from a
 * request and a response, and the US-only inference multiplier.
 */
it('reads the reply text of an anthropic message from its content blocks', function (): void {
    expect((new Anthropic)->extractResponse($this->loadMockResponse('claude/message.json')))->toContain('renewable energy');
});

it('reads tokens, model, stop reason and text from a flat-content response', function (): void {
    $response = $this->loadMockResponse('claude/claude-opus-4-6.json');
    $provider = new Anthropic;

    $metrics = $provider->extractMetrics($response);

    expect($metrics->tokens->promptTokens)->toBe(44)
        ->and($metrics->tokens->completionTokens)->toBe(70)
        ->and($provider->extractModel($response))->toBe('claude-opus-4-6')
        ->and($provider->extractFinishReason($response))->toBe('end_turn')
        ->and($provider->extractResponse($response))->toContain('quantum');
});

it('matches both the content-block and the flat-content response shapes', function (): void {
    $handler = new MessageHandler;

    expect($handler->matchesResponse([
        'type' => 'message',
        'content' => [['type' => 'text', 'text' => 'Hello']],
        'stop_reason' => 'end_turn',
    ]))->toBeTrue()
        ->and($handler->matchesResponse([
            'type' => 'text',
            'content' => 'Hello',
            'stop_reason' => 'end_turn',
        ]))->toBeTrue();
});

it('maps the usage an anthropic response reports to a pricing tier', function (array $usage, ?string $tier): void {
    expect((new Anthropic)->extractPricingTierFromResponse(['usage' => $usage]))->toBe($tier);
})->with([
    'fast mode' => [['speed' => 'fast', 'service_tier' => 'standard'], 'fast'],
    'priority' => [['service_tier' => 'priority'], 'priority'],
    'batch' => [['service_tier' => 'batch'], 'batch'],
    'standard' => [['service_tier' => 'standard'], 'standard'],
    'standard speed only' => [['speed' => 'standard'], 'standard'],
    'nothing reported' => [['input_tokens' => 1], null],
]);

it('maps the speed and service tier a request asks for to a pricing tier', function (array $request, ?string $tier): void {
    expect((new Anthropic)->extractPricingTierFromRequest($request))->toBe($tier);
})->with([
    'fast mode' => [['speed' => 'fast'], 'fast'],
    'standard only' => [['service_tier' => 'standard_only'], 'standard'],
    'auto' => [['service_tier' => 'auto'], null],
]);

it('applies the US-only inference multiplier only when the response reports it', function (): void {
    $provider = new Anthropic;

    expect($provider->extractCostMultiplier(['usage' => ['inference_geo' => 'us']], []))->toBe(1.1)
        ->and($provider->extractCostMultiplier(['usage' => ['inference_geo' => 'global']], ['inference_geo' => 'us']))->toBeNull()
        ->and($provider->extractCostMultiplier(['usage' => ['input_tokens' => 5]], []))->toBeNull();
});

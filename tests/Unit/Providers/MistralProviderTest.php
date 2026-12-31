<?php

declare(strict_types=1);

use Spectra\Providers\Mistral\Handlers\ChatHandler;

/**
 * The Mistral chat handler reads cache hits from each usage field Mistral
 * has reported them in, and leaves the thinking out of the answer.
 */
it('reads cache hits from every usage field Mistral uses', function (): void {
    $handler = new ChatHandler;

    expect($handler->tokensFromUsage(['prompt_tokens' => 100, 'completion_tokens' => 1, 'prompt_tokens_details' => ['cached_tokens' => 40]])->cachedTokens)->toBe(40)
        ->and($handler->tokensFromUsage(['prompt_tokens' => 100, 'completion_tokens' => 1, 'prompt_token_details' => ['cached_tokens' => 30]])->cachedTokens)->toBe(30)
        ->and($handler->tokensFromUsage(['prompt_tokens' => 100, 'completion_tokens' => 1, 'num_cached_tokens' => 20])->cachedTokens)->toBe(20);
});

it('extracts only the answer text from thinking chunks', function (): void {
    $handler = $this->mistralProvider()->resolveHandler('/v1/chat/completions');

    expect($handler->extractResponse($this->loadMockResponse('mistral/chat-reasoning.json')))->toBe('John is 22 years old.');
});

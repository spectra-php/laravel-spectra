<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use Spectra\Models\SpectraRequest;

/**
 * The ready-made Guzzle handler stacks in the container: one per provider
 * slug, each tracking calls as that provider whatever host they go to.
 */
it("tracks a call through a provider's handler stack as that provider", function (string $provider, string $path): void {
    $stack = resolve("spectra.guzzle.handler.{$provider}");
    $stack->setHandler(new MockHandler([new Response(200, ['Content-Type' => 'application/json'], json_encode($this->loadMockResponse('openai/chat_completion_cache_writes.json'), JSON_THROW_ON_ERROR))]));

    (new Client(['handler' => $stack]))->post("https://gateway.example.com{$path}", ['json' => ['model' => 'gpt-4o', 'messages' => []]]);

    expect(SpectraRequest::query()->sole()->provider)->toBe($provider);
})->with([
    'openai' => ['openai', '/v1/chat/completions'],
    'groq' => ['groq', '/openai/v1/chat/completions'],
]);

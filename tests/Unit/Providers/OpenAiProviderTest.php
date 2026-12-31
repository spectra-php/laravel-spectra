<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Spectra\Providers\OpenAI\Handlers\BackgroundResponseHandler;
use Spectra\Providers\OpenAI\Handlers\ImageHandler;
use Spectra\Providers\OpenAI\Handlers\ResponsesImageHandler;
use Spectra\Providers\OpenAI\Handlers\TextHandler;
use Spectra\Providers\OpenAI\Handlers\TranscriptionHandler;
use Spectra\Providers\OpenAI\OpenAI;
use Spectra\Providers\OpenAI\OpenAiUsage;

/**
 * The OpenAI provider: specialist handler resolution on /v1/responses,
 * background polling routes, service tiers, usage normalisation, and the
 * image and transcription branches the feature tests don't reach.
 */
it('extracts content from multiple choices', function (): void {
    $response = [
        'object' => 'chat.completion',
        'model' => 'gpt-4o',
        'choices' => [
            ['index' => 0, 'message' => ['content' => 'Response 1'], 'finish_reason' => 'stop'],
            ['index' => 1, 'message' => ['content' => 'Response 2'], 'finish_reason' => 'stop'],
            ['index' => 2, 'message' => ['content' => 'Response 3'], 'finish_reason' => 'stop'],
        ],
        'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 30],
    ];

    $content = $this->openAiProvider()->extractResponse($response);

    expect($content)->toBe("Response 1\nResponse 2\nResponse 3");
});

it('extracts image urls from dall-e response', function (): void {
    $response = $this->loadMockResponse('openai/image_generation.json');

    $content = (new ImageHandler)->extractResponse($response);

    expect($content)->toContain('example-image-1.png')
        ->and($content)->toContain('example-image-2.png');
});

it('extracts base64 indicator from dall-e response', function (): void {
    $response = [
        'created' => 1700000000,
        'data' => [
            ['b64_json' => 'iVBORw0KGgoAAAANSUhEUg...'],
        ],
    ];

    $content = (new ImageHandler)->extractResponse($response);

    expect($content)->toBe('[base64 image data]');
});

it('skips invalid base64 images during media storage', function (): void {
    $handler = new ImageHandler;

    $stored = $handler->storeMedia('req_invalid_b64', [
        'data' => [
            ['b64_json' => '@@@not-base64@@@'],
        ],
    ]);

    expect($stored)->toBe([]);
});

it('uses response content type when storing image urls', function (): void {
    Http::fake([
        'https://example.com/image' => Http::response('fake-image-binary', 200, [
            'Content-Type' => 'image/webp',
        ]),
    ]);

    $stored = (new ImageHandler)->storeMedia('req_image_url_extension', [
        'data' => [
            ['url' => 'https://example.com/image'],
        ],
    ]);

    expect($stored)->toHaveCount(1)
        ->and($stored[0])->toEndWith('.webp');
});

it('extracts no tokens from dall-e response', function (): void {
    $response = $this->loadMockResponse('openai/image_generation.json');

    $metrics = (new ImageHandler)->extractMetrics(['prompt' => 'A cat'], $response);

    expect($metrics->tokens)->toBeNull();
});

it('returns empty metrics for unknown endpoint', function (): void {
    $metrics = $this->openAiProvider()->extractMetrics([], '/v1/unknown');

    expect($metrics->tokens)->toBeNull()
        ->and($metrics->image)->toBeNull();
});

it('extracts duration from verbose transcription response', function (): void {
    $response = $this->loadMockResponse('openai/transcription_verbose.json');

    $metrics = (new TranscriptionHandler)->extractMetrics(['model' => 'whisper-1'], $response);

    expect($metrics->audio->durationSeconds)->toBe(3.45);
});

it('extracts usage tokens from gpt-4o-transcribe response', function (): void {
    $response = [
        'text' => 'Hello world',
        'usage' => [
            'prompt_tokens' => 100,
            'completion_tokens' => 50,
        ],
    ];

    $metrics = (new TranscriptionHandler)->extractMetrics([], $response);

    expect($metrics->tokens->promptTokens)->toBe(100)
        ->and($metrics->tokens->completionTokens)->toBe(50);
});

it('resolves responses image handler for responses endpoint with image generation response', function (): void {
    $response = $this->loadMockResponse('openai/responses_image_generation.json');

    $handler = $this->openAiProvider()->resolveHandler('/v1/responses', $response);

    expect($handler)->toBeInstanceOf(ResponsesImageHandler::class);
});

it('resolves text handler for responses endpoint with text-only response data', function (): void {
    $response = $this->loadMockResponse('openai/response.json');

    $handler = $this->openAiProvider()->resolveHandler('/v1/responses', $response);

    expect($handler)->toBeInstanceOf(TextHandler::class);
});

it('extracts both token and image metrics from a Responses image call', function (): void {
    $response = $this->loadMockResponse('openai/responses_image_generation.json');

    $metrics = (new ResponsesImageHandler)->extractMetrics([], $response);

    expect($metrics->tokens->promptTokens)->toBe(50)
        ->and($metrics->tokens->completionTokens)->toBe(120)
        ->and($metrics->image->count)->toBe(1);
});

it('extracts the text content of a Responses image call', function (): void {
    $response = $this->loadMockResponse('openai/responses_image_generation.json');

    $content = (new ResponsesImageHandler)->extractResponse($response);

    expect($content)->toContain('[base64 image data]')
        ->and($content)->toContain('Here is the image you requested.');
});

it('maps openai service tiers to pricing tiers', function (?string $serviceTier, ?string $expected): void {
    expect(OpenAI::pricingTierFor($serviceTier))->toBe($expected);
})->with([
    'scale bills at standard rates' => ['scale', 'standard'],
    'flex' => ['flex', 'flex'],
    'fast is the renamed priority' => ['fast', 'priority'],
    'ultrafast' => ['ultrafast', 'ultrafast'],
    'batch' => ['batch', 'batch'],
    'unknown' => ['turbo', null],
    'missing' => [null, null],
]);

it('reads the hd image tier from the request quality', function (): void {
    $provider = $this->openAiProvider();

    expect($provider->extractPricingTierFromRequest(['model' => 'dall-e-3', 'quality' => 'hd']))->toBe('hd')
        ->and($provider->extractPricingTierFromRequest(['model' => 'gpt-image-1', 'quality' => 'high']))->toBeNull()
        ->and($provider->extractPricingTierFromRequest(['service_tier' => 'fast']))->toBe('priority');
});

it('counts audio and image input as uncached tokens', function (): void {
    $tokens = OpenAiUsage::fromResponses([
        'input_tokens' => 1000,
        'input_tokens_details' => [
            'cached_tokens' => 300,
            'audio_tokens' => 400,
            'image_tokens' => 200,
            'cached_tokens_details' => ['audio_tokens' => 100, 'image_tokens' => 50],
        ],
        'output_tokens' => 80,
        'output_tokens_details' => ['reasoning_tokens' => 30, 'audio_tokens' => 40],
    ]);

    expect($tokens->promptTokens)->toBe(1000)
        ->and($tokens->cachedTokens)->toBe(300)
        ->and($tokens->audioInputTokens)->toBe(300)
        ->and($tokens->imageInputTokens)->toBe(150)
        ->and($tokens->completionTokens)->toBe(80)
        ->and($tokens->reasoningTokens)->toBe(30)
        ->and($tokens->audioOutputTokens)->toBe(40);
});

it('routes background polls and cancels to the background handler', function (): void {
    $provider = $this->openAiProvider();

    expect($provider->resolveHandler('/v1/responses/resp_abc123'))->toBeInstanceOf(BackgroundResponseHandler::class)
        ->and($provider->resolveHandler('/v1/responses/resp_abc123/cancel'))->toBeInstanceOf(BackgroundResponseHandler::class)
        ->and($provider->resolveHandler('/v1/responses/compact'))->toBeInstanceOf(TextHandler::class)
        ->and($provider->resolveHandler('/v1/responses/compact'))->not->toBeInstanceOf(BackgroundResponseHandler::class)
        ->and($provider->resolveHandler('/v1/responses/resp_abc123/input_items'))->toBeNull();
});

it('records only finished background responses', function (): void {
    $handler = new BackgroundResponseHandler;

    expect($handler->shouldSkipResponse(['object' => 'response', 'background' => true, 'status' => 'in_progress']))->toBeTrue()
        ->and($handler->shouldSkipResponse(['object' => 'response', 'background' => true, 'status' => 'completed']))->toBeFalse()
        ->and($handler->shouldSkipResponse(['object' => 'response', 'background' => true, 'status' => 'cancelled']))->toBeFalse()
        ->and($handler->shouldSkipResponse(['object' => 'response', 'background' => false, 'status' => 'completed']))->toBeTrue()
        ->and($handler->shouldSkipResponse(['object' => 'response', 'deleted' => true]))->toBeTrue()
        ->and($handler->shouldSkipResponse(['object' => 'response.input_tokens', 'input_tokens' => 11]))->toBeTrue();
});

it('never claims a response by shape for background polling', function (): void {
    $response = $this->loadMockResponse('openai/response.json');

    expect($this->openAiProvider()->resolveHandler('', $response))->toBeInstanceOf(TextHandler::class)
        ->and($this->openAiProvider()->resolveHandler('', $response))->not->toBeInstanceOf(BackgroundResponseHandler::class);
});

it('measures a background response from its own timestamps', function (array $timestamps, ?int $latency): void {
    expect((new BackgroundResponseHandler)->extractProviderLatency($timestamps))->toBe($latency);
})->with([
    'Unix seconds' => [['created_at' => 1_770_410_000, 'completed_at' => 1_770_410_063], 63_000],
    'ISO-8601' => [['created_at' => '2026-09-01T10:00:00.250Z', 'completed_at' => '2026-09-01T10:01:30.750Z'], 90_500],
    'an unfinished response' => [['created_at' => 1_770_410_000, 'completed_at' => null], null],
]);

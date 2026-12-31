<?php

declare(strict_types=1);

use Spectra\Facades\Spectra as SpectraFacade;
use Spectra\Models\SpectraRequest;
use Spectra\Spectra;

/**
 * The Spectra manager and facade: recording a request's success or failure
 * by hand, track(), clearing the globals, and the testing fake.
 */
it('records the status and token counts of a successful request', function (): void {
    $manager = resolve(Spectra::class);
    $context = $manager->startRequest('openai', 'gpt-4o');
    $context->httpStatus = 200;

    $request = $manager->recordSuccess($context, ['content' => 'Hello!'], ['prompt_tokens' => 10, 'completion_tokens' => 5]);

    expect($request->status_code)->toBe(200)
        ->and($request->prompt_tokens)->toBe(10)
        ->and($request->completion_tokens)->toBe(5)
        ->and($request->total_tokens)->toBe(15);
});

it('records the status code of a failed request', function (): void {
    $manager = resolve(Spectra::class);
    $context = $manager->startRequest('openai', 'gpt-4o');

    $request = $manager->recordFailure($context, new Exception('API Error'), 500);

    expect($request->status_code)->toBe(500);
});

it('records a track() call with its provider and the model display name', function (): void {
    SpectraFacade::track('anthropic', 'claude-sonnet-4-20250514', fn (): array => [
        'content' => 'Response',
        'usage' => ['input_tokens' => 100, 'output_tokens' => 50],
    ]);

    $request = SpectraRequest::query()->sole();

    expect($request->provider)->toBe('anthropic')
        ->and($request->model)->toBe('Claude Sonnet 4');
});

it('reads the duration of a binary TTS response and prices it by its characters', function (): void {
    $manager = resolve(Spectra::class);
    $context = $manager->startRequest('openai', 'tts-1', [
        'endpoint' => '/v1/audio/speech',
        'request_data' => ['model' => 'tts-1', 'input' => 'Hello world', 'response_format' => 'wav'],
    ]);
    $context->rawResponseBody = $this->generateSilentWav();

    $request = $manager->recordSuccess($context, []);

    // tts-1: 1500 cents per 1M characters × 11 characters = 0.0165¢
    expect($request->model_type)->toBe('tts')
        ->and($request->duration_seconds)->toEqualWithDelta(1.0, 0.1)
        ->and((float) $request->total_cost_in_cents)->toEqualWithDelta(0.0165, 0.000001);
});

it('reads the response id of an SDK response object through its toArray()', function (): void {
    $manager = resolve(Spectra::class);
    $context = $manager->startRequest('openai', 'gpt-4o');
    $response = new class
    {
        /**
         * @return array<string, string>
         */
        public function toArray(): array
        {
            return ['id' => 'chatcmpl-obj456', 'content' => 'Hello!'];
        }
    };

    $request = $manager->recordSuccess($context, $response, ['prompt_tokens' => 10, 'completion_tokens' => 5]);

    expect($request->response_id)->toBe('chatcmpl-obj456');
});

it('drops a trace id set with withTraceId() on clearGlobals()', function (): void {
    $manager = resolve(Spectra::class);
    $manager->withTraceId('my-trace-123');

    $manager->clearGlobals();

    expect($manager->startRequest('openai', 'gpt-4o')->traceId)->not->toBe('my-trace-123');
});

it('records tracked requests on the fake for its assertions', function (): void {
    SpectraFacade::fake();

    SpectraFacade::track('openai', 'gpt-4o', fn (): array => ['content' => 'Hello']);

    SpectraFacade::assertRequestCount(1);
    SpectraFacade::assertProviderUsed('openai');
    SpectraFacade::assertModelUsed('gpt-4o');
});

it('gives every call of one request the same generated request id', function (): void {
    config(['spectra.tracking.capture_request_id' => true]);

    SpectraFacade::track('openai', 'gpt-4o', fn (): array => ['content' => 'Hello']);
    SpectraFacade::track('openai', 'gpt-4o', fn (): array => ['content' => 'Hello again']);

    expect(SpectraRequest::query()->pluck('laravel_request_id')->unique())->toHaveCount(1);
});

it('applies the globals to the calls on the fake', function (): void {
    $fake = SpectraFacade::fake();
    SpectraFacade::withTraceId('trace-of-the-test');
    SpectraFacade::withPricingTier('batch');

    SpectraFacade::track('openai', 'gpt-4o', fn (): array => ['content' => 'Hello']);

    $context = $fake->getRecorded()[0]['context'];

    expect($context->traceId)->toBe('trace-of-the-test')
        ->and($context->pricingTier)->toBe('batch');
});

it('sets a redaction callback on the fake', function (): void {
    SpectraFacade::fake();

    expect(fn () => SpectraFacade::redactUsing(fn (string $text): string => $text))->not->toThrow(Throwable::class);
});

it('records a failed track() call on the fake', function (): void {
    SpectraFacade::fake();

    expect(fn () => SpectraFacade::track('openai', 'gpt-4o', fn (): never => throw new Exception('Test error')))
        ->toThrow(Exception::class, 'Test error');

    SpectraFacade::assertFailed();
});

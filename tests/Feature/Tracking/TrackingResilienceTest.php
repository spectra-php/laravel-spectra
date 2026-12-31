<?php

declare(strict_types=1);

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Spectra\Facades\Spectra;
use Spectra\Models\SpectraDailyStat;
use Spectra\Models\SpectraRequest;
use Spectra\Models\SpectraSpan;
use Spectra\Providers\OpenAI\OpenAI;
use Spectra\Support\Tracking\RequestPersister;
use Spectra\Support\Tracking\ResponseProcessor;

/**
 * Tracking never breaks the host app: a wrong option, a failing tracking step
 * or a media download that fails is reported, a provider field of the wrong
 * type is read as missing, and the request is still recorded with whatever
 * could be read, including its cost.
 */
describe('Spectra::track()', function (): void {
    it('returns the callback result when recording it fails', function (): void {
        Exceptions::fake();
        $this->mock(ResponseProcessor::class)
            ->shouldReceive('processResponse')
            ->andThrow(new TypeError('handler read a malformed field'));

        $result = Spectra::track('openai', 'gpt-4.1', fn (): array => ['answer' => 42]);

        expect($result)->toBe(['answer' => 42]);
        Exceptions::assertReported(TypeError::class);
    });

    it('makes the AI call when an option is of the wrong type', function (): void {
        Exceptions::fake();

        $result = Spectra::track('openai', 'gpt-4.1', fn (): array => ['answer' => 42], ['tags' => 'not-a-list', 'metadata' => 'not-a-list']);

        expect($result)->toBe(['answer' => 42])
            ->and(SpectraRequest::query()->count())->toBe(1);
        Exceptions::assertReported(TypeError::class);
    });

    it('makes the AI call when the signed-in user cannot be looked up', function (): void {
        Exceptions::fake();
        Auth::shouldReceive('user')->andThrow(new RuntimeException('the token service is down'));

        $result = Spectra::track('openai', 'gpt-4.1', fn (): array => ['answer' => 42]);

        expect($result)->toBe(['answer' => 42]);
        Exceptions::assertReported(RuntimeException::class);
    });

    it('takes a conversation id and a prompt version given as numbers', function (): void {
        Spectra::track('openai', 'gpt-4.1', fn (): array => ['answer' => 42], ['conversation_id' => 42, 'prompt_name' => 'support', 'prompt_version' => 3]);

        expect(SpectraRequest::query()->sole())
            ->conversation_id->toBe('42')
            ->prompt_version->toBe('3');
    });

    it('records a response that holds bytes JSON cannot, with its daily stats', function (): void {
        Spectra::track('openai', 'gpt-4.1', fn (): array => ['audio' => "\xFF\xFB\x90"]);

        expect(SpectraRequest::query()->sole()->response['audio'])->toBe('[binary data]')
            ->and(SpectraDailyStat::query()->sum('request_count'))->toEqual(1);
    });

    it('saves the span of a tool that returns bytes', function (): void {
        Spectra::tool('render_chart', fn (): string => "\x89PNG\xFF");

        expect(SpectraSpan::query()->sole()->name)->toBe('render_chart');
    });

    it('rethrows the callback exception when recording the failure fails', function (): void {
        Exceptions::fake();
        $this->mock(RequestPersister::class)
            ->shouldReceive('persist')
            ->andThrow(new RuntimeException('database is down'));

        expect(fn () => Spectra::track('openai', 'gpt-4.1', fn (): never => throw new LogicException('the app failed')))
            ->toThrow(LogicException::class, 'the app failed');
        Exceptions::assertReported(RuntimeException::class);
    });
});

describe('Spectra::stream()', function (): void {
    it('keeps yielding text and records the stream when a chunk is malformed', function (): void {
        Exceptions::fake();
        $tracker = Spectra::stream('openai', 'gpt-4.1');
        $chunks = [
            ['choices' => [['delta' => ['content' => 'Hel']]]],
            // An error event whose message is not a string, and a finish reason that is not one.
            ['type' => 'error', 'error' => ['message' => ['nested' => 'oops']]],
            ['choices' => [['delta' => ['content' => 'lo'], 'finish_reason' => ['stop']]]],
            ['choices' => [], 'usage' => ['prompt_tokens' => 19, 'completion_tokens' => 10]],
        ];

        $content = '';
        foreach ($tracker->track($chunks) as $text) {
            $content .= $text;
        }
        $row = $tracker->finish();

        expect($content)->toBe('Hello')
            ->and($row->exists)->toBeTrue()
            ->and($row->prompt_tokens)->toBe(19)
            ->and($row->total_cost_in_cents)->toBeGreaterThan(0);
    });

    it('yields the text when its request cannot be started, and reports that once', function (): void {
        Exceptions::fake();
        $tracker = Spectra::stream('openai', 'gpt-4.1', ['tags' => 'not-a-list']);

        $content = collect($tracker->track([
            ['choices' => [['delta' => ['content' => 'Hel']]]],
            ['choices' => [['delta' => ['content' => 'lo']]]],
        ]))->implode('');

        expect($content)->toBe('Hello');
        Exceptions::assertReportedCount(1);
    });

    it('returns an unsaved request when recording the stream fails', function (): void {
        Exceptions::fake();
        $this->mock(ResponseProcessor::class)
            ->shouldReceive('processResponse')
            ->andThrow(new TypeError('handler read a malformed field'));
        $tracker = Spectra::stream('openai', 'gpt-4.1');

        foreach ($tracker->track([['choices' => [['delta' => ['content' => 'Hi']]]]]) as $text) {
            //
        }

        expect($tracker->finish()->exists)->toBeFalse()
            ->and($tracker->isFinished())->toBeTrue();
        Exceptions::assertReported(TypeError::class);
    });
});

describe('ResponseProcessor', function (): void {
    it('records an OpenAI chat response whose fields have the wrong types, with its cost', function (): void {
        Exceptions::fake();
        $body = $this->loadMockResponse('openai/completion.json');
        $body['id'] = ['chatcmpl-B9MBs8CjcvOU2jLn4n570S5qMJKcT'];
        $body['model'] = ['gpt-4.1'];
        $body['choices'][0]['finish_reason'] = ['stop'];
        $body['choices'][0]['message']['content'] = ['text' => ['Hello!']];
        Http::fake(['api.openai.com/*' => Http::response($body)]);

        $response = Http::post('https://api.openai.com/v1/chat/completions', ['model' => 'gpt-4.1']);

        $row = SpectraRequest::query()->sole();

        // gpt-4.1: $2 in / $8 out per 1M tokens: (19 × 200 + 10 × 800) / 1M = 0.0118¢
        expect($response->successful())->toBeTrue()
            ->and($row->model)->toBe('GPT-4.1')
            ->and($row->response_id)->toBeNull()
            ->and($row->finish_reason)->toBeNull()
            ->and($row->prompt_tokens)->toBe(19)
            ->and($row->total_cost_in_cents)->toEqualWithDelta(0.0118, 0.000001);
        // A field of the wrong type is read as missing, which is not an error.
        Exceptions::assertNothingReported();
    });

    it('records a failed request with the raw body when the error message is not a string', function (): void {
        Http::fake(['api.openai.com/*' => Http::response(['error' => ['message' => ['quota' => 'exceeded']]], 429)]);

        Http::post('https://api.openai.com/v1/chat/completions', ['model' => 'gpt-4.1']);

        expect(SpectraRequest::query()->sole()->error_message)->toBe('{"error":{"message":{"quota":"exceeded"}}}')
            ->and(SpectraRequest::query()->sole()->status_code)->toBe(429);
    });

    it('records a Gemini image response whose parts have the wrong types, with its cost', function (): void {
        Exceptions::fake();
        config()->set('spectra.storage.media.enabled', value: true);
        config()->set('spectra.storage.media.disk', 'spectra-test');
        Storage::fake('spectra-test');
        $body = $this->loadMockResponse('google/generate-content-image.json');
        $body['modelVersion'] = ['gemini-3.1-flash-image'];
        $body['candidates'][0]['content']['parts'][] = 'not a part';
        $body['candidates'][0]['content']['parts'][] = ['inlineData' => ['mimeType' => ['image/png'], 'data' => 42]];
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response($body)]);

        Http::withHeaders(['x-goog-api-key' => 'test-key'])
            ->post('https://generativelanguage.googleapis.com/v1beta/models/gemini-3.1-flash-image:generateContent', [
                'contents' => [['role' => 'user', 'parts' => [['text' => 'Hello']]]],
            ]);

        $row = SpectraRequest::query()->sole();

        // Gemini 3.1 Flash Image: (20×50 + (30 + 200)×300 + 1120×6000) / 1M = 6.79¢
        expect($row->model_type)->toBe('image')
            ->and($row->image_count)->toBe(1)
            ->and($row->total_cost_in_cents)->toEqualWithDelta(6.79, 0.000001);
        Exceptions::assertNothingReported();
    });

    it('records the request with its cost when a handler step throws', function (): void {
        Exceptions::fake();
        app()->instance('spectra.provider.openai', new class extends OpenAI
        {
            public function extractFinishReason(mixed $response, string $endpoint = ''): ?string
            {
                throw new TypeError('finish_reason is not a string');
            }
        });
        Http::fake(['api.openai.com/*' => Http::response($this->loadMockResponse('openai/completion.json'))]);

        Http::post('https://api.openai.com/v1/chat/completions', ['model' => 'gpt-4.1']);

        $row = SpectraRequest::query()->sole();

        // gpt-4.1: (19 × 200 + 10 × 800) / 1M = 0.0118¢
        expect($row->finish_reason)->toBeNull()
            ->and($row->response_id)->toBe('chatcmpl-B9MBs8CjcvOU2jLn4n570S5qMJKcT')
            ->and($row->total_cost_in_cents)->toEqualWithDelta(0.0118, 0.000001);
        Exceptions::assertReported(TypeError::class);
    });
});

describe('media downloads', function (): void {
    it('stores the other images and still records the request when one download fails', function (): void {
        Exceptions::fake();
        config()->set('spectra.storage.media.enabled', value: true);
        config()->set('spectra.storage.media.disk', 'spectra-test');
        Storage::fake('spectra-test');
        $body = $this->loadMockResponse('replicate/prediction-flux-1.1-pro.json');
        $body['output'] = ['https://replicate.delivery/a/broken.webp', 'https://replicate.delivery/b/fine.webp'];
        Http::fake([
            'api.replicate.com/*' => Http::response($body, 201),
            'replicate.delivery/a/*' => fn (): never => throw new ConnectionException('Connection timed out'),
            'replicate.delivery/b/*' => Http::response('webp-bytes', 200, ['Content-Type' => 'image/webp']),
        ]);

        Http::post('https://api.replicate.com/v1/predictions', ['version' => 'black-forest-labs/flux-1.1-pro', 'input' => ['prompt' => 'x']]);

        $row = SpectraRequest::query()->sole();

        expect($row->media_storage_path)->toHaveCount(1)
            ->and(Storage::disk('spectra-test')->get($row->media_storage_path[0]))->toBe('webp-bytes')
            ->and($row->total_cost_in_cents)->toBeGreaterThan(0);
        Exceptions::assertReported(ConnectionException::class);
    });

    it('keeps the other inline images when the disk refuses one', function (string $url, string $fixture, string $image, string $list): void {
        Exceptions::fake();
        config()->set('spectra.storage.media.enabled', value: true);
        config()->set('spectra.storage.media.disk', 'spectra-test');
        Storage::set('spectra-test', $disk = Mockery::mock(Filesystem::class));
        $disk->shouldReceive('put')->times(3)->andReturn(true, false, true);
        $body = $this->loadMockResponse($fixture);
        data_set($body, $list, array_fill(0, 3, data_get($body, $image)));
        Http::fake(['*' => Http::response($body)]);

        Http::post($url, ['model' => $body['model'] ?? 'gpt-image-1', 'prompt' => 'x']);

        $row = SpectraRequest::query()->sole();

        expect($row->media_storage_path)->toBe(["spectra/{$row->id}/0.png", "spectra/{$row->id}/2.png"]);
        Exceptions::assertReported(RuntimeException::class);
    })->with([
        'OpenAI images' => ['https://api.openai.com/v1/images/generations', 'openai/image_generation_gpt_image_1.json', 'data.0', 'data'],
        'OpenAI responses' => ['https://api.openai.com/v1/responses', 'openai/responses_image_generation.json', 'output.0', 'output'],
        'Gemini' => ['https://generativelanguage.googleapis.com/v1beta/models/gemini-3.1-flash-image:generateContent', 'google/generate-content-image.json', 'candidates.0.content.parts.1', 'candidates.0.content.parts'],
        'OpenRouter chat' => ['https://openrouter.ai/api/v1/chat/completions', 'openrouter/image.json', 'choices.0.message.images.0', 'choices.0.message.images'],
        'OpenRouter images' => ['https://openrouter.ai/api/v1/images', 'openrouter/images.json', 'data.0', 'data'],
    ]);

    it('records the request without a media path when the disk refuses the file', function (): void {
        Exceptions::fake();
        config()->set('spectra.storage.media.enabled', value: true);
        config()->set('spectra.storage.media.disk', 'spectra-test');
        // A disk that isn't set to throw answers false when it can't write.
        Storage::set('spectra-test', Mockery::mock(Filesystem::class, ['put' => false]));
        Http::fake(['api.groq.com/*' => Http::response('RIFF$'.str_repeat("\0", 64), 200, ['Content-Type' => 'audio/wav'])]);

        Http::post('https://api.groq.com/openai/v1/audio/speech', ['model' => 'canopylabs/orpheus-v1-english', 'voice' => 'troy', 'input' => 'Hello there.', 'response_format' => 'wav']);

        $row = SpectraRequest::query()->sole();

        expect($row->media_storage_path)->toBeNull()
            ->and($row->total_cost_in_cents)->toBeGreaterThan(0);
        Exceptions::assertReported(RuntimeException::class);
    });
});

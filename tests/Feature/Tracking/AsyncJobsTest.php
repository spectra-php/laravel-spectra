<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Spectra\Models\SpectraDailyStat;
use Spectra\Models\SpectraRequest;
use Spectra\Support\Tracking\RequestWriter;

/**
 * Async jobs: the model is remembered from the submit request when the poll
 * can't name it (kept encrypted, since it holds the prompt), a poll from another job keeps who made the call and the trace
 * it was made in, and a JSON reply to a `stream: true` request is not treated
 * as a stream.
 */
it('remembers the model of a queued fal job when the result URL drops its sub-path', function (): void {
    $id = '764cabcf-b745-4b3e-ae38-1200304cf45b';

    Http::fake([
        'queue.fal.run/fal-ai/flux/dev' => Http::response($this->loadMockResponse('falai/queue-submit.json')),
        "queue.fal.run/fal-ai/flux/requests/{$id}" => Http::response($this->loadMockResponse('falai/queue-result-flux-dev.json')),
    ]);

    Http::post('https://queue.fal.run/fal-ai/flux/dev', ['prompt' => 'a sunset over mountains']);
    Http::get("https://queue.fal.run/fal-ai/flux/requests/{$id}");

    $row = SpectraRequest::query()->sole();

    // 1024×768 → 1 MP, 1920×1080 → 2 MP (rounded up per image) = 3 MP × 2.5¢.
    expect($row->model)->toBe('FLUX.1 Dev')
        ->and($row->response_id)->toBe($id)
        ->and((float) $row->total_cost_in_cents)->toEqualWithDelta(7.5, 1e-9);
});

it('keeps the prompt of a running job unreadable in the cache', function (): void {
    Http::fake(['queue.fal.run/*' => Http::response($this->loadMockResponse('falai/queue-submit.json'))]);

    Http::post('https://queue.fal.run/fal-ai/flux/dev', ['prompt' => 'a portrait of Dana Smith']);

    $cached = Cache::get('spectra:job-model:falai:'.sha1('764cabcf-b745-4b3e-ae38-1200304cf45b'));

    expect($cached)->not->toBeNull()
        ->and(serialize($cached))->not->toContain('Dana Smith');
});

it('reads a job an earlier version cached unencrypted', function (): void {
    $id = '764cabcf-b745-4b3e-ae38-1200304cf45b';
    Cache::put('spectra:job-model:falai:'.sha1($id), ['model' => 'fal-ai/flux/dev', 'request' => ['prompt' => 'a sunset']]);
    Http::fake(['queue.fal.run/*' => Http::response($this->loadMockResponse('falai/queue-result-flux-dev.json'))]);

    Http::get("https://queue.fal.run/fal-ai/flux/requests/{$id}");

    expect(SpectraRequest::query()->sole()->model)->toBe('FLUX.1 Dev');
});

it('bills a job to who started it, in the trace it was started in, when a poll without a trackable finishes it', function (): void {
    $job = ['provider' => 'replicate', 'model' => 'black-forest-labs/flux-dev', 'model_type' => 'image', 'response_id' => 'job-1', 'status_code' => 200];
    $writer = resolve(RequestWriter::class);

    $writer->write([...$job, 'trackable_type' => 'App\\Models\\User', 'trackable_id' => '1', 'trace_id' => 'trace-of-the-submit', 'total_cost_in_cents' => 0]);
    $writer->write([...$job, 'trackable_type' => null, 'trackable_id' => null, 'trace_id' => 'trace-of-the-poll', 'total_cost_in_cents' => 80]);

    expect(SpectraRequest::query()->sole())
        ->trackable_type->toBe('App\\Models\\User')
        ->trackable_id->toBe('1')
        ->trace_id->toBe('trace-of-the-submit')
        ->and(SpectraDailyStat::query()->where('trackable_id', '1')->sole()->total_cost_in_cents)->toEqualWithDelta(80.0, 1e-9);
});

it('does not treat a JSON reply to a stream request as a stream', function (): void {
    Http::fake(['api.openai.com/*' => Http::response($this->loadMockResponse('openai/completion.json'))]);

    Http::post('https://api.openai.com/v1/chat/completions', ['model' => 'gpt-4.1', 'stream' => true, 'messages' => []]);

    $row = SpectraRequest::query()->sole();

    expect($row->is_streaming)->toBeFalse()
        ->and($row->prompt_tokens)->toBe(19)
        ->and($row->completion_tokens)->toBe(10);
});

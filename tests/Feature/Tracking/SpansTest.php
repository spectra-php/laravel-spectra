<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spectra\Enums\SpanKind;
use Spectra\Enums\SpanStatus;
use Spectra\Facades\Spectra;
use Spectra\Integrations\OpenTelemetry\DefaultSpanBuilder;
use Spectra\Models\SpectraRequest;
use Spectra\Models\SpectraSpan;
use Spectra\Support\RequestTransformer;
use Spectra\Support\Tracking\SpanStack;
use Spectra\Support\Tracking\SpanWriter;
use Spectra\Tests\Fixtures\CallsAiJob;
use Spectra\Tests\Fixtures\QueuesAiJob;

/**
 * Spans make a trace a tree: Spectra::span() blocks, and the request, job or
 * command the calls ran in, each with the calls and spans inside it as
 * children.
 */
function servingHttp(bool $http): void
{
    (new ReflectionProperty(app(), 'isRunningInConsole'))->setValue(app(), ! $http);
}

function callOpenAi(): void
{
    Http::post('https://api.openai.com/v1/chat/completions', ['model' => 'gpt-4o']);
}

beforeEach(function (): void {
    config()->set('queue.default', 'sync');
    $completion = $this->loadMockResponse('openai/completion.json');
    // Each call its own response id: a repeated one is read as a poll of the same call.
    Http::fake(['api.openai.com/*' => fn () => Http::response([...$completion, 'id' => 'chatcmpl-'.bin2hex(random_bytes(6))])]);
});

afterEach(function (): void {
    servingHttp(http: false);
});

it('records a span with its name, attributes and timing, and returns the result', function (): void {
    $result = Spectra::span('retrieve-docs', fn (): string => 'three documents', ['top_k' => 3]);

    $span = SpectraSpan::query()->sole();

    expect($result)->toBe('three documents')
        ->and($span->name)->toBe('retrieve-docs')
        ->and($span->kind)->toBe(SpanKind::Span)
        ->and($span->status)->toBe(SpanStatus::Ok)
        ->and($span->attributes)->toEqual(['top_k' => 3])
        ->and($span->trace_id)->toBe(Spectra::currentTraceId())
        ->and($span->ended_at->greaterThanOrEqualTo($span->started_at))->toBeTrue();
});

it('makes the AI calls and spans inside a span its children', function (): void {
    Spectra::span('answer-question', function (): void {
        Spectra::span('retrieve-docs', fn () => callOpenAi());
        callOpenAi();
    });

    $outer = SpectraSpan::query()->where('name', 'answer-question')->sole();
    $inner = SpectraSpan::query()->where('name', 'retrieve-docs')->sole();
    [$first, $second] = SpectraRequest::query()->oldest('started_at')->get()->all();

    expect($inner->parent_span_id)->toBe($outer->span_id)
        ->and($first->parent_span_id)->toBe($inner->span_id)
        ->and($second->parent_span_id)->toBe($outer->span_id)
        ->and($first->span_id)->toHaveLength(16)
        ->and($first->span_id)->not->toBe($second->span_id);
});

it('marks a span that threw as failed and re-throws the exception', function (): void {
    expect(fn () => Spectra::span('charge-card', fn (): never => throw new RuntimeException('Card declined')))
        ->toThrow(RuntimeException::class, 'Card declined');

    $span = SpectraSpan::query()->sole();

    expect($span->status)->toBe(SpanStatus::Error)
        ->and($span->error_type)->toBe(RuntimeException::class)
        ->and($span->error_message)->toBe('Card declined');
});

it('starts a trace for a span outside one and ends it with the span', function (): void {
    config()->set('spectra.tracking.trace_per_request', value: false);

    Spectra::span('nightly-digest', fn () => callOpenAi());

    $span = SpectraSpan::query()->sole();

    expect(SpectraRequest::query()->sole()->trace_id)->toBe($span->trace_id)
        ->and(Spectra::currentTraceId())->toBeNull();
});

it('gives a queued job that makes AI calls a span with its calls inside', function (): void {
    dispatch(new CallsAiJob);

    $job = SpectraSpan::query()->sole();

    expect($job->kind)->toBe(SpanKind::Job)
        ->and($job->name)->toBe(CallsAiJob::class)
        ->and(SpectraRequest::query()->sole()->parent_span_id)->toBe($job->span_id);
});

it('stores no span for a job that makes no AI call', function (): void {
    dispatch(new CallsAiJob(callsAi: false));

    expect(SpectraSpan::query()->count())->toBe(0);
});

it('puts a job dispatched inside a span under that span', function (): void {
    // A block body: an arrow function would return the PendingDispatch, which
    // dispatches only once it is destroyed, after the span has closed.
    Spectra::span('import-catalog', function (): void {
        dispatch(new CallsAiJob);
    });

    $span = SpectraSpan::query()->where('name', 'import-catalog')->sole();
    $job = SpectraSpan::query()->where('kind', SpanKind::Job->value)->sole();

    expect($job->parent_span_id)->toBe($span->span_id)
        ->and($job->trace_id)->toBe($span->trace_id);
});

it('gives an Artisan command that makes AI calls a span', function (): void {
    resolve(ConsoleKernel::class)->rerouteSymfonyCommandEvents();
    Artisan::command('spectra:digest', fn () => callOpenAi());

    Artisan::call('spectra:digest');

    $command = SpectraSpan::query()->sole();

    expect($command->kind)->toBe(SpanKind::Command)
        ->and($command->name)->toBe('artisan spectra:digest')
        ->and(SpectraRequest::query()->sole()->parent_span_id)->toBe($command->span_id);
});

it('gives an HTTP request that makes AI calls a span under its traceparent', function (): void {
    servingHttp(http: true);
    Route::post('/chats/{chat}', function (): string {
        callOpenAi();

        return 'ok';
    });

    $this->post('/chats/7', [], ['traceparent' => '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01'])->assertOk();

    $request = SpectraSpan::query()->sole();

    expect($request->kind)->toBe(SpanKind::Request)
        ->and($request->name)->toBe('POST /chats/{chat}')
        ->and($request->parent_span_id)->toBe('00f067aa0ba902b7')
        ->and(SpectraRequest::query()->sole()->parent_span_id)->toBe($request->span_id);
});

it('saves the request span too when a synchronous job inside it made the only call', function (): void {
    servingHttp(http: true);
    Route::post('/imports', function (): string {
        dispatch(new CallsAiJob);

        return 'ok';
    });

    $this->post('/imports')->assertOk();

    $request = SpectraSpan::query()->where('kind', SpanKind::Request->value)->sole();
    $job = SpectraSpan::query()->where('kind', SpanKind::Job->value)->sole();

    expect($job->parent_span_id)->toBe($request->span_id);
});

/**
 * Queue jobs on the database queue, so each runs later in a worker with only
 * what its payload carries, as in production.
 */
function useDatabaseQueue(): void
{
    Schema::create('jobs', function ($table): void {
        $table->id();
        $table->string('queue')->index();
        $table->longText('payload');
        $table->unsignedTinyInteger('attempts');
        $table->unsignedInteger('reserved_at')->nullable();
        $table->unsignedInteger('available_at');
        $table->unsignedInteger('created_at');
    });

    config()->set('queue.default', 'database');
}

function workQueue(): void
{
    servingHttp(http: false);
    // The worker quits before its first job once the process passes --memory
    // (128 MB by default), which the whole suite does.
    Artisan::call('queue:work', ['connection' => 'database', '--stop-when-empty' => true, '--sleep' => 0, '--memory' => 4096]);
}

it('saves the request and job a queued job came from when they made no AI call', function (): void {
    useDatabaseQueue();
    servingHttp(http: true);
    Route::post('/conversations', function (): string {
        dispatch(new QueuesAiJob);

        return 'ok';
    });

    $this->post('/conversations')->assertOk();

    expect(SpectraSpan::query()->count())->toBe(0);

    workQueue();

    $request = SpectraSpan::query()->where('kind', SpanKind::Request->value)->sole();
    $between = SpectraSpan::query()->where('name', QueuesAiJob::class)->sole();
    $job = SpectraSpan::query()->where('name', CallsAiJob::class)->sole();

    expect($request->name)->toBe('POST /conversations')
        ->and($request->parent_span_id)->toBeNull()
        ->and($request->attributes)->toEqual([SpanStack::INFERRED_ATTRIBUTE => true])
        ->and($between->parent_span_id)->toBe($request->span_id)
        ->and($between->attributes)->toEqual([SpanStack::INFERRED_ATTRIBUTE => true])
        ->and($job->parent_span_id)->toBe($between->span_id)
        ->and($job->attributes)->toBeNull()
        ->and(collect([$request, $between, $job])->pluck('trace_id')->unique()->all())->toBe([$request->trace_id])
        ->and(SpectraRequest::query()->sole()->parent_span_id)->toBe($job->span_id);
});

it('keeps the request its own span when it made AI calls after queuing the job', function (): void {
    useDatabaseQueue();
    servingHttp(http: true);
    Route::post('/chat', function (): string {
        dispatch(new QueuesAiJob);
        callOpenAi();

        return 'ok';
    });

    $this->post('/chat')->assertOk();
    workQueue();

    $request = SpectraSpan::query()->where('kind', SpanKind::Request->value)->sole();

    expect($request->attributes)->toBeNull()
        ->and(SpectraSpan::query()->where('name', QueuesAiJob::class)->sole()->parent_span_id)->toBe($request->span_id);
});

it('replaces a stand-in span with the span itself when that arrives later', function (): void {
    $writer = resolve(SpanWriter::class);
    $row = [
        'trace_id' => (string) Str::uuid(),
        'span_id' => 'a1b2c3d4e5f60718',
        'parent_span_id' => null,
        'name' => 'POST /chat',
        'kind' => SpanKind::Request->value,
        'origin' => 'POST /chat',
        'started_at' => now()->subSeconds(3),
        'ended_at' => now()->subSeconds(2),
        'duration_ms' => 1000,
        'status' => SpanStatus::Ok->value,
        'error_type' => null,
        'error_message' => null,
    ];

    $writer->save([...$row, 'attributes' => [SpanStack::INFERRED_ATTRIBUTE => true]]);
    $writer->save([...$row, 'ended_at' => now(), 'duration_ms' => 3000, 'status' => SpanStatus::Error->value, 'attributes' => null]);
    // A later stand-in never overwrites the span.
    $writer->save([...$row, 'attributes' => [SpanStack::INFERRED_ATTRIBUTE => true]]);

    $span = SpectraSpan::query()->sole();

    expect($span->duration_ms)->toBe(3000)
        ->and($span->status)->toBe(SpanStatus::Error)
        ->and($span->attributes)->toBeNull();
});

it('stores no root spans when root_spans is off', function (): void {
    config()->set('spectra.tracking.root_spans', value: false);

    dispatch(new CallsAiJob);

    expect(SpectraSpan::query()->count())->toBe(0)
        ->and(SpectraRequest::query()->sole()->parent_span_id)->toBeNull();
});

it('keeps recording calls when the spans table does not exist yet', function (): void {
    Log::spy();
    Schema::connection(config('spectra.storage.connection'))->drop('spectra_spans');

    Spectra::span('first', fn () => callOpenAi());
    Spectra::span('second', fn (): null => null);

    expect(SpectraRequest::query()->count())->toBe(1);

    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message) => Str::contains($message, 'spectra_spans'));
});

it('exports a call under its stored span id', function (): void {
    config()->set('spectra.integrations.opentelemetry.enabled', value: true);
    Http::fake([
        'api.openai.com/*' => Http::response($this->loadMockResponse('openai/completion.json')),
        'localhost:4318/*' => Http::response([], 200),
    ]);

    Spectra::span('answer-question', fn () => callOpenAi(), ['tenant' => 'acme']);

    $call = SpectraRequest::query()->sole();

    expect((new DefaultSpanBuilder)->build(resolve(RequestTransformer::class)->transform($call))['spanId'])->toBe($call->span_id);
});

it('exports a Spectra::span() block with its kind and attributes', function (): void {
    config()->set('spectra.integrations.opentelemetry.enabled', value: true);
    Http::fake([
        'api.openai.com/*' => Http::response($this->loadMockResponse('openai/completion.json')),
        'localhost:4318/*' => Http::response([], 200),
    ]);

    Spectra::span('answer-question', fn () => callOpenAi(), ['tenant' => 'acme']);

    $span = SpectraSpan::query()->sole();
    $exported = collect(Http::recorded())
        ->filter(fn ($pair) => Str::contains($pair[0]->url(), '4318'))
        ->map(fn ($pair) => $pair[0]->data()['resourceSpans'][0]['scopeSpans'][0]['spans'][0])
        ->keyBy('name');

    expect($exported['answer-question'])->toMatchArray(['spanId' => $span->span_id, 'kind' => 1])
        ->and($exported['answer-question']['attributes'])->toContain(['key' => 'tenant', 'value' => ['stringValue' => 'acme']]);
});

it('prunes spans older than the cutoff', function (): void {
    $this->travelTo(now()->subDays(3));
    Spectra::span('old', fn (): null => null);
    $this->travelBack();
    Spectra::span('recent', fn (): null => null);

    $this->artisan('spectra:prune', ['--hours' => 24])->assertSuccessful();

    expect(SpectraSpan::query()->pluck('name')->all())->toBe(['recent']);
});

it('records spans in memory with the fake', function (): void {
    Spectra::fake();

    $result = Spectra::span('retrieve-docs', fn (): string => 'docs', ['top_k' => 3]);

    expect($result)->toBe('docs')
        ->and(SpectraSpan::query()->count())->toBe(0);

    Spectra::assertSpanRecorded('retrieve-docs', fn (array $span): bool => $span['attributes'] === ['top_k' => 3]);
});

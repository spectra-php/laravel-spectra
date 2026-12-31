<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Spectra\Models\SpectraRequest;

/**
 * Perplexity: Agent API responses, Sonar chat completions and embeddings sent
 * to api.perplexity.ai are recorded under `perplexity`, at the cost the
 * response reports (`usage.cost.total_cost`), streamed or not.
 */
it('records an agent response made with an effort level under the model that answered', function (string $path): void {
    Http::fake(['api.perplexity.ai/*' => Http::response($this->loadMockResponse('perplexity/agent-web-search.json'))]);

    Http::post("https://api.perplexity.ai{$path}", ['effort' => 'low', 'input' => 'What does MMLU measure?']);

    $record = SpectraRequest::query()->sole();

    // usage.cost.total_cost: $0.00232 = 0.232 cents, web search fee included
    expect($record->provider)->toBe('perplexity')
        ->and($record->model)->toBe('openai/gpt-6-luna')
        ->and($record->model_type)->toBe('text')
        ->and($record->prompt_tokens)->toBe(12213)
        ->and($record->completion_tokens)->toBe(267)
        ->and($record->cached_tokens)->toBe(2938)
        ->and($record->cache_write_tokens)->toBe(9269)
        ->and($record->tool_call_counts)->toEqual(['web_search' => 1])
        ->and($record->finish_reason)->toBe('completed')
        ->and((float) $record->total_cost_in_cents)->toEqualWithDelta(0.232, 1e-9);
})->with(['/v1/agent', '/v1/responses']);

it('records a streamed agent response with the model and cost of its last event', function (): void {
    $response = $this->loadMockResponse('perplexity/agent-web-search.json');
    $event = fn (array $data): string => "event: {$data['type']}\ndata: ".json_encode($data, JSON_THROW_ON_ERROR)."\n\n";
    $sse = $event(['type' => 'response.created', 'sequence_number' => 0, 'response' => ['id' => $response['id'], 'model' => 'low', 'status' => 'in_progress']])
        .$event(['type' => 'response.output_text.delta', 'sequence_number' => 1, 'delta' => 'MMLU measures'])
        .$event(['type' => 'response.output_text.delta', 'sequence_number' => 2, 'delta' => ' accuracy.'])
        .$event(['type' => 'response.completed', 'sequence_number' => 3, 'response' => $response]);
    Http::fake(['api.perplexity.ai/*' => Http::response($sse, 200, ['Content-Type' => 'text/event-stream'])]);

    Http::post('https://api.perplexity.ai/v1/agent', ['effort' => 'low', 'input' => 'What does MMLU measure?', 'stream' => true])->body();

    $record = SpectraRequest::query()->sole();

    // usage.cost.total_cost of response.completed: $0.00232 = 0.232 cents
    expect($record->is_streaming)->toBeTrue()
        ->and($record->model)->toBe('openai/gpt-6-luna')
        ->and($record->response_id)->toBe('resp_38e6840a-a49d-4e83-80ae-632f918328ab')
        ->and($record->prompt_tokens)->toBe(12213)
        ->and($record->completion_tokens)->toBe(267)
        ->and($record->tool_call_counts)->toEqual(['web_search' => 1])
        ->and((float) $record->total_cost_in_cents)->toEqualWithDelta(0.232, 1e-9);
});

it('records a failed agent stream with the message perplexity sends beside the response', function (): void {
    $sse = 'data: '.json_encode(['type' => 'response.output_text.delta', 'sequence_number' => 1, 'delta' => 'MMLU'], JSON_THROW_ON_ERROR)."\n\n"
        .'data: '.json_encode(['type' => 'response.failed', 'sequence_number' => 2, 'error' => ['message' => 'Upstream model unavailable']], JSON_THROW_ON_ERROR)."\n\n";
    Http::fake(['api.perplexity.ai/*' => Http::response($sse, 200, ['Content-Type' => 'text/event-stream'])]);

    Http::post('https://api.perplexity.ai/v1/agent', ['model' => 'openai/gpt-6-luna', 'input' => 'What does MMLU measure?', 'stream' => true])->body();

    expect(SpectraRequest::query()->sole()->error_message)->toBe('Upstream model unavailable');
});

it('records a background agent run once, when a poll returns it finished', function (): void {
    $finished = [...$this->loadMockResponse('perplexity/agent-web-search.json'), 'background' => true];
    $pending = [...$finished, 'status' => 'in_progress', 'output' => [], 'usage' => null];
    Http::fake(['api.perplexity.ai/*' => Http::sequence()
        ->push([...$pending, 'status' => 'queued'])
        ->push($pending)
        ->push($finished)
        ->push($finished)]);

    Http::post('https://api.perplexity.ai/v1/agent', ['effort' => 'low', 'input' => 'What does MMLU measure?', 'background' => true]);
    Http::get("https://api.perplexity.ai/v1/agent/{$finished['id']}");

    expect(SpectraRequest::query()->count())->toBe(0);

    Http::get("https://api.perplexity.ai/v1/agent/{$finished['id']}");
    Http::get("https://api.perplexity.ai/v1/agent/{$finished['id']}");

    $record = SpectraRequest::query()->sole();

    expect($record->model)->toBe('openai/gpt-6-luna')
        ->and($record->request['input'])->toBe('What does MMLU measure?')
        ->and((float) $record->total_cost_in_cents)->toEqualWithDelta(0.232, 1e-9);
});

it('records a background agent run that ends failed as a failed request', function (): void {
    $failed = [...$this->loadMockResponse('perplexity/agent-web-search.json'), 'background' => true, 'status' => 'failed', 'error' => ['message' => 'The run timed out']];
    Http::fake(['api.perplexity.ai/*' => Http::response($failed)]);

    Http::get("https://api.perplexity.ai/v1/responses/{$failed['id']}");

    expect(SpectraRequest::query()->sole()->error_message)->toBe('The run timed out');
});

it('does not record a stored agent response again when it is fetched', function (): void {
    $response = $this->loadMockResponse('perplexity/agent-web-search.json');
    Http::fake(['api.perplexity.ai/*' => Http::response($response)]);

    Http::get("https://api.perplexity.ai/v1/agent/{$response['id']}");

    expect(SpectraRequest::query()->count())->toBe(0);
});

it('records the cost perplexity reports for a sonar chat completion', function (string $path): void {
    Http::fake(['api.perplexity.ai/*' => Http::response($this->loadMockResponse('perplexity/chat.json'))]);

    Http::post("https://api.perplexity.ai{$path}", ['model' => 'sonar-pro', 'messages' => []]);

    $record = SpectraRequest::query()->sole();

    // usage.cost.total_cost: $0.0292 = 2.92 cents, the $0.006 request fee included
    expect($record->provider)->toBe('perplexity')
        ->and($record->model)->toBe('sonar-pro')
        ->and($record->model_type)->toBe('text')
        ->and($record->prompt_tokens)->toBe(28)
        ->and($record->completion_tokens)->toBe(1541)
        ->and($record->finish_reason)->toBe('stop')
        ->and((float) $record->total_cost_in_cents)->toEqualWithDelta(2.92, 1e-9);
})->with(['/chat/completions', '/v1/sonar']);

it('adds the citation and reasoning tokens deep research bills on their own to the totals', function (): void {
    Http::fake(['api.perplexity.ai/*' => Http::response($this->loadMockResponse('perplexity/chat-deep-research.json'))]);

    Http::post('https://api.perplexity.ai/chat/completions', ['model' => 'sonar-deep-research', 'messages' => []]);

    $record = SpectraRequest::query()->sole();

    // Input: 33 prompt + 19028 citation tokens. Output: 11395 completion + 193947 reasoning tokens.
    // usage.cost.total_cost: $0.816 = 81.6 cents
    expect($record->prompt_tokens)->toBe(19061)
        ->and($record->completion_tokens)->toBe(205342)
        ->and($record->reasoning_tokens)->toBe(193947)
        ->and($record->tool_call_counts)->toEqual(['web_search' => 21])
        ->and((float) $record->total_cost_in_cents)->toEqualWithDelta(81.6, 1e-9);
});

it('records a streamed sonar completion with the usage and cost of its last chunk', function (): void {
    $chunk = fn (array $fields): string => 'data: '.json_encode(['id' => '74c299b6', 'object' => 'chat.completion.chunk', 'created' => 1779896060, 'model' => 'sonar-deep-research', ...$fields], JSON_THROW_ON_ERROR)."\n\n";
    $sse = $chunk(['choices' => [['index' => 0, 'delta' => ['role' => 'assistant', 'content' => 'Quantum'], 'finish_reason' => null]], 'usage' => ['prompt_tokens' => 28, 'completion_tokens' => 1, 'total_tokens' => 29, 'cost' => ['input_tokens_cost' => 0, 'output_tokens_cost' => 0, 'total_cost' => 0]]])
        .$chunk(['choices' => [['index' => 0, 'delta' => ['content' => ' computing.'], 'finish_reason' => 'stop']], 'usage' => $this->loadMockResponse('perplexity/chat-deep-research.json')['usage']]);
    Http::fake(['api.perplexity.ai/*' => Http::response($sse, 200, ['Content-Type' => 'text/event-stream'])]);

    Http::post('https://api.perplexity.ai/chat/completions', ['model' => 'sonar-deep-research', 'stream' => true, 'messages' => []])->body();

    $record = SpectraRequest::query()->sole();

    // usage.cost.total_cost on the last chunk: $0.816 = 81.6 cents
    expect($record->is_streaming)->toBeTrue()
        ->and($record->prompt_tokens)->toBe(19061)
        ->and($record->completion_tokens)->toBe(205342)
        ->and($record->tool_call_counts)->toEqual(['web_search' => 21])
        ->and($record->finish_reason)->toBe('stop')
        ->and((float) $record->total_cost_in_cents)->toEqualWithDelta(81.6, 1e-9);
});

it('records the cost perplexity reports for embeddings', function (): void {
    Http::fake(['api.perplexity.ai/*' => Http::response($this->loadMockResponse('perplexity/embeddings.json'))]);

    Http::post('https://api.perplexity.ai/v1/embeddings', ['model' => 'pplx-embed-v1-4b', 'input' => ['one', 'two']]);

    $record = SpectraRequest::query()->sole();

    // usage.cost.total_cost: $0.00006 = 0.006 cents
    expect($record->provider)->toBe('perplexity')
        ->and($record->model)->toBe('pplx-embed-v1-4b')
        ->and($record->model_type)->toBe('embedding')
        ->and($record->prompt_tokens)->toBe(2000)
        ->and($record->completion_tokens)->toBe(0)
        ->and((float) $record->total_cost_in_cents)->toEqualWithDelta(0.006, 1e-9);
});

it('leaves the vectors of contextualized embeddings out of the stored response', function (string $path): void {
    Http::fake(['api.perplexity.ai/*' => Http::response($this->loadMockResponse('perplexity/embeddings-contextualized.json'))]);

    Http::post("https://api.perplexity.ai{$path}", ['model' => 'pplx-embed-v2-context-0.6b', 'input' => [['one', 'two'], ['three']]]);

    $record = SpectraRequest::query()->sole();

    // usage.cost.total_cost: $0.00003 = 0.003 cents
    expect($record->model_type)->toBe('embedding')
        ->and((float) $record->total_cost_in_cents)->toEqualWithDelta(0.003, 1e-9)
        ->and(json_encode($record->response, JSON_THROW_ON_ERROR))->not->toContain('Av4BAwD9')
        ->and(json_encode($record->response, JSON_THROW_ON_ERROR))->not->toContain('AQID');
})->with(['/v1/embeddings', '/v1/contextualizedembeddings']);

it('does not track the orchestrator, which reports no cost', function (): void {
    Http::fake(['api.perplexity.ai/*' => Http::response($this->loadMockResponse('perplexity/chat.json'))]);

    Http::post('https://api.perplexity.ai/orchestrator/v1/chat/completions', ['model' => 'perplexity/glm-5.3', 'messages' => []]);

    expect(SpectraRequest::query()->count())->toBe(0);
});

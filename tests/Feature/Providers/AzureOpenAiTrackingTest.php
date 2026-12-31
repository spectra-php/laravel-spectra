<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Spectra\Models\SpectraRequest;
use Spectra\Support\ProviderRegistry;

/**
 * Azure OpenAI tracking through the HTTP client. Azure serves the OpenAI API
 * from its own resource hosts under /openai/deployments/{deployment}/... or
 * /openai/v1/... paths; requests are recorded as OpenAI with the path
 * normalized to the OpenAI /v1 endpoint. Costs are worked out by hand from
 * the catalog's openai prices (cents per 1M tokens).
 */
it('records azure chat completions as openai on the v1 endpoint', function (string $url): void {
    Http::fake(['*' => Http::response($this->loadMockResponse('openai/azure_chat_completion.json'))]);

    // Deployment requests name no model; it comes from the response.
    Http::post($url, ['messages' => [['role' => 'user', 'content' => 'When does the contract renew?']]]);

    $row = SpectraRequest::query()->sole();

    // gpt-4.1 standard: in 200, out 800. (1000*200 + 200*800) / 1M = 0.36
    expect($row->provider)->toBe('openai')
        ->and($row->endpoint)->toBe('/v1/chat/completions')
        ->and($row->model)->toBe('GPT-4.1')
        ->and($row->prompt_tokens)->toBe(1000)
        ->and($row->completion_tokens)->toBe(200)
        ->and($row->finish_reason)->toBe('stop')
        ->and((float) $row->total_cost_in_cents)->toEqualWithDelta(0.36, 1e-9);
})->with([
    'deployment on openai.azure.com' => ['https://contoso.openai.azure.com/openai/deployments/gpt-41-prod/chat/completions?api-version=2024-10-21'],
    'v1 api on services.ai.azure.com' => ['https://mspa-portal-resource.services.ai.azure.com/openai/v1/chat/completions'],
]);

it('records azure embeddings as openai embeddings with their cost', function (): void {
    Http::fake(['*' => Http::response($this->loadMockResponse('openai/embedding.json'))]);

    Http::post('https://contoso.openai.azure.com/openai/deployments/embeddings/embeddings?api-version=2024-10-21', ['input' => 'hello']);

    $row = SpectraRequest::query()->sole();

    // text-embedding-3-small: 5 tokens × 2 cents per 1M = 0.00001¢
    expect($row->provider)->toBe('openai')
        ->and($row->endpoint)->toBe('/v1/embeddings')
        ->and($row->model)->toBe('Text Embedding 3 Small')
        ->and($row->model_type)->toBe('embedding')
        ->and($row->prompt_tokens)->toBe(5)
        ->and((float) $row->total_cost_in_cents)->toEqualWithDelta(0.00001, 1e-12);
});

it('maps the azure responses preview api to the v1 responses endpoint', function (): void {
    Http::fake(['*' => Http::response($this->loadMockResponse('openai/response.json'))]);

    Http::post('https://contoso.openai.azure.com/openai/responses?api-version=2025-04-01-preview', ['model' => 'gpt-4.1', 'input' => 'Hi']);

    $row = SpectraRequest::query()->sole();

    // gpt-4.1 standard (in 200, out 800): (36×200 + 87×800) / 1M = 0.0768
    expect($row->provider)->toBe('openai')
        ->and($row->endpoint)->toBe('/v1/responses')
        ->and($row->model)->toBe('GPT-4.1')
        ->and($row->model_type)->toBe('text')
        ->and($row->prompt_tokens)->toBe(36)
        ->and($row->completion_tokens)->toBe(87)
        ->and((float) $row->total_cost_in_cents)->toEqualWithDelta(0.0768, 1e-9);
});

it('names an image or speech call after its deployment when the response names no model', function (): void {
    Http::fake([
        'contoso.openai.azure.com/openai/deployments/dall-e-3/*' => Http::response($this->loadMockResponse('openai/image_generation.json')),
        'contoso.openai.azure.com/openai/deployments/tts-1/*' => Http::response('ID3fake-mp3-bytes', 200, ['Content-Type' => 'audio/mpeg']),
    ]);

    Http::post('https://contoso.openai.azure.com/openai/deployments/dall-e-3/images/generations?api-version=2024-10-21', ['prompt' => 'A lighthouse at dusk', 'n' => 2]);
    Http::post('https://contoso.openai.azure.com/openai/deployments/tts-1/audio/speech?api-version=2024-10-21', ['voice' => 'alloy', 'input' => 'Hello world']);

    $image = SpectraRequest::query()->where('model_type', 'image')->sole();
    $speech = SpectraRequest::query()->where('model_type', 'tts')->sole();

    // dall-e-3 standard: 4¢ per image × 2; tts-1: 1500¢ per 1M characters × 11.
    expect($image->model)->toBe('DALL-E 3')
        ->and($image->endpoint)->toBe('/v1/images/generations')
        ->and($image->image_count)->toBe(2)
        ->and((float) $image->total_cost_in_cents)->toEqualWithDelta(8.0, 1e-9)
        ->and($speech->model)->toBe('TTS')
        ->and($speech->input_characters)->toBe(11)
        ->and((float) $speech->total_cost_in_cents)->toEqualWithDelta(0.0165, 1e-9);
});

it('does not track non-usage azure endpoints', function (): void {
    Http::fake(['*' => Http::response(['object' => 'list', 'data' => []])]);

    Http::get('https://contoso.openai.azure.com/openai/models?api-version=2024-10-21');
    Http::get('https://contoso.openai.azure.com/openai/deployments/gpt-41-prod/files');

    expect(SpectraRequest::query()->count())->toBe(0);
});

it('records requests to a custom azure domain configured through laravel-ai', function (): void {
    config([
        'ai.providers.openai.url' => 'https://api.openai.com/v1',
        'ai.providers.azure.url' => 'https://ai-gateway.contoso.com',
    ]);
    app()->forgetInstance(ProviderRegistry::class);

    Http::fake(['*' => Http::response($this->loadMockResponse('openai/azure_chat_completion.json'))]);

    Http::post('https://ai-gateway.contoso.com/openai/deployments/gpt-41-prod/chat/completions?api-version=2024-10-21', [
        'messages' => [['role' => 'user', 'content' => 'Hi']],
    ]);

    $row = SpectraRequest::query()->sole();

    // gpt-4.1 standard: in 200, out 800. (1000*200 + 200*800) / 1M = 0.36
    expect($row->provider)->toBe('openai')
        ->and($row->endpoint)->toBe('/v1/chat/completions')
        ->and((float) $row->total_cost_in_cents)->toEqualWithDelta(0.36, 1e-9);
});

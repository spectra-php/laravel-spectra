<?php

declare(strict_types=1);

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Spectra\Exceptions\MediaUnavailableException;
use Spectra\Facades\Spectra;
use Spectra\Http\Controllers\Api\DownloadVideoController;
use Spectra\Http\Controllers\Api\ServeAudioController;
use Spectra\Http\Controllers\Api\ServeImageController;
use Spectra\Http\Controllers\Api\ShowRequestController;
use Spectra\Http\Controllers\Api\TagsController;
use Spectra\Models\SpectraRequest;
use Spectra\Models\SpectraTag;

/**
 * Dashboard endpoints that serve stored media, request details, trace
 * totals and tags.
 */
it('serves a persisted image with the stored mime type', function () {
    Storage::fake('local');
    Storage::disk('local')->put('spectra/req-1/0.webp', 'webp-bytes');

    $request = SpectraRequest::factory()->create([
        'model_type' => 'image',
        'media_storage_path' => ['spectra/req-1/0.webp'],
    ]);

    $response = app()->call([app(ServeImageController::class), '__invoke'], [
        'id' => $request->id,
        'index' => 0,
    ]);

    expect($response->getStatusCode())->toBe(200)
        ->and($response->headers->get('Content-Type'))->toBe('image/webp')
        ->and($response->getContent())->toBe('webp-bytes');
});

it('rejects image requests for non-image records', function () {
    $request = SpectraRequest::factory()->create(['model_type' => 'text']);

    app()->call([app(ServeImageController::class), '__invoke'], [
        'id' => $request->id,
        'index' => 0,
    ]);
})->throws(MediaUnavailableException::class);

it('answers 404 over HTTP when a request has no image to serve', function () {
    Gate::define('viewSpectra', fn ($user = null) => true);
    $request = SpectraRequest::factory()->create(['model_type' => 'text']);

    $this->getJson("/spectra/api/requests/{$request->id}/images/0")->assertNotFound();
});

it('streams persisted videos with the real extension and mime type', function () {
    Storage::fake('local');
    Storage::disk('local')->put('spectra/req-2/0.webm', 'webm-bytes');

    $request = SpectraRequest::factory()->create([
        'model_type' => 'video',
        'media_storage_path' => ['spectra/req-2/0.webm'],
    ]);

    $response = app()->call([app(DownloadVideoController::class), '__invoke'], [
        'id' => $request->id,
    ]);

    expect($response->getStatusCode())->toBe(200)
        ->and($response->headers->get('Content-Type'))->toBe('video/webm')
        ->and($response->headers->get('Content-Disposition'))->toContain('.webm');
});

it('sends the whole persisted video with its length', function () {
    Gate::define('viewSpectra', fn ($user = null) => true);
    Storage::fake('local');
    Storage::disk('local')->put('spectra/req-2/0.mp4', 'mp4-bytes');
    $request = SpectraRequest::factory()->create(['model_type' => 'video', 'media_storage_path' => ['spectra/req-2/0.mp4']]);

    $this->get("/spectra/api/requests/{$request->id}/video")
        ->assertOk()
        ->assertHeader('Content-Length', '9')
        ->assertStreamedContent('mp4-bytes');
});

it('answers 404 for a persisted video the disk cannot read', function () {
    Gate::define('viewSpectra', fn ($user = null) => true);
    // A disk that isn't set to throw gives null for a file it can't open.
    Storage::set('local', Mockery::mock(Filesystem::class, ['exists' => true, 'size' => 9, 'readStream' => null]));
    $request = SpectraRequest::factory()->create(['model_type' => 'video', 'media_storage_path' => ['spectra/req-2/0.mp4']]);

    $this->getJson("/spectra/api/requests/{$request->id}/video")->assertNotFound();
});

it('exposes request and response payloads on the details endpoint', function () {
    $request = SpectraRequest::factory()->create([
        'model_type' => 'text',
        'request' => ['model' => 'gpt-4o', 'messages' => [['role' => 'user', 'content' => 'hi']]],
        'response' => ['choices' => [['message' => ['content' => 'hello']]]],
    ]);

    $response = app()->call([app(ShowRequestController::class), '__invoke'], [
        'id' => $request->id,
    ]);
    $json = $response->toArray();

    // Hidden by default on the model, but the detail endpoint re-exposes them.
    expect($json['request']['model'] ?? null)->toBe('gpt-4o')
        ->and($json['response']['choices'][0]['message']['content'] ?? null)->toBe('hello');
});

it('serves persisted tts audio with the stored mime type', function () {
    Storage::fake('local');
    Storage::disk('local')->put('spectra/req-3/0.wav', 'wav-bytes');

    $request = SpectraRequest::factory()->create([
        'model_type' => 'tts',
        'media_storage_path' => ['spectra/req-3/0.wav'],
    ]);

    $response = app()->call([app(ServeAudioController::class), '__invoke'], [
        'id' => $request->id,
        'action' => null,
    ]);

    expect($response->getStatusCode())->toBe(200)
        ->and($response->headers->get('Content-Type'))->toBe('audio/wav')
        ->and($response->getContent())->toBe('wav-bytes');
});

it('streams Sora videos from the configured OpenAI base URL', function () {
    config(['spectra.api_keys.openai' => 'sk-test', 'spectra.endpoint_urls.openai' => 'https://gateway.example.com/openai/v1/']);
    Http::fake(['gateway.example.com/*' => Http::response('mp4-bytes')]);
    $request = SpectraRequest::factory()->create(['provider' => 'openai', 'model_type' => 'video', 'response' => ['id' => 'video_123']]);

    $response = app()->call([app(DownloadVideoController::class), '__invoke'], ['id' => $request->id]);

    expect($response->getStatusCode())->toBe(200);
    Http::assertSent(fn ($sent) => $sent->url() === 'https://gateway.example.com/openai/v1/videos/video_123/content');
});

it('answers without a server error when OpenAI does not serve a Sora video', function (int $openAiStatus, int $expected) {
    Gate::define('viewSpectra', fn ($user = null) => true);
    config(['spectra.api_keys.openai' => 'sk-test']);
    Http::fake(['api.openai.com/*' => Http::response(['error' => ['message' => 'Video not found']], $openAiStatus)]);
    $request = SpectraRequest::factory()->create(['provider' => 'openai', 'model_type' => 'video', 'response' => ['id' => 'video_123']]);

    $this->getJson("/spectra/api/requests/{$request->id}/video")->assertStatus($expected);
})->with([
    'a video OpenAI deleted' => [404, 404],
    'an OpenAI failure' => [500, 502],
]);

it('answers 404 when a stored Sora response has no usable video id', function () {
    $request = SpectraRequest::factory()->create(['provider' => 'openai', 'model_type' => 'video', 'response' => ['id' => '']]);

    app()->call([app(DownloadVideoController::class), '__invoke'], ['id' => $request->id]);
})->throws(MediaUnavailableException::class);

it('leaves failed calls out of a trace total cost', function () {
    $current = SpectraRequest::factory()->create(['trace_id' => '0b6f3a52-6d47-4a5e-9a51-2a7c1f0e9d11', 'status_code' => 200, 'total_cost_in_cents' => 40]);
    SpectraRequest::factory()->create(['trace_id' => '0b6f3a52-6d47-4a5e-9a51-2a7c1f0e9d11', 'status_code' => 500, 'total_cost_in_cents' => 900]);

    $json = app()->call([app(ShowRequestController::class), '__invoke'], ['id' => $current->id])->toArray();

    expect($json['trace']['request_count'])->toBe(2)
        ->and($json['trace']['total_cost_in_cents'])->toEqualWithDelta(40.0, 0.0001);
});

it('shows a request without its trace card and says the trace migrations are missing until they run', function () {
    Schema::table('spectra_requests', function (Blueprint $table) {
        $table->dropIndex('spectra_requests_trace_id_started_at_index');
        $table->dropColumn(['started_at', 'origin', 'span_id']);
    });
    Log::spy();
    Spectra::withTraceId('0b6f3a52-6d47-4a5e-9a51-2a7c1f0e9d11');
    Spectra::track('openai', 'gpt-4o', fn () => ['choices' => [['message' => ['content' => 'Hi']]]]);
    Spectra::track('openai', 'gpt-4o', fn () => ['choices' => [['message' => ['content' => 'Again']]]]);
    $current = SpectraRequest::query()->firstOrFail();

    $json = app()->call([app(ShowRequestController::class), '__invoke'], ['id' => $current->id])->toArray();

    expect($json['trace_migrated'])->toBeFalse()
        ->and($json['trace'])->toBeNull()
        ->and($json['model'])->toBe('GPT-4o');
});

it('shows a Replicate image request by its output URL', function () {
    $prediction = $this->loadMockResponse('replicate/prediction-flux-1.1-pro.json');
    $request = SpectraRequest::factory()->create(['model_type' => 'image', 'response' => $prediction]);

    $json = app()->call([app(ShowRequestController::class), '__invoke'], ['id' => $request->id])->toArray();

    expect($json['image_urls'])->toBe([$prediction['output']]);
});

it('shows every image of a Replicate request whose output is a list', function () {
    $urls = ['https://replicate.delivery/a.webp', 'https://replicate.delivery/b.webp'];
    $request = SpectraRequest::factory()->create(['model_type' => 'image', 'response' => ['output' => $urls]]);

    $json = app()->call([app(ShowRequestController::class), '__invoke'], ['id' => $request->id])->toArray();

    expect($json['image_urls'])->toBe($urls);
});

it('answers 404 for a stored image index when the output is only a URL', function () {
    $request = SpectraRequest::factory()->create([
        'model_type' => 'image',
        'response' => $this->loadMockResponse('replicate/prediction-flux-1.1-pro.json'),
    ]);

    app()->call([app(ServeImageController::class), '__invoke'], ['id' => $request->id, 'index' => 0]);
})->throws(MediaUnavailableException::class);

it('gives each stored image the URL that serves it when an earlier output has none', function () {
    Gate::define('viewSpectra', fn ($user = null) => true);
    $request = SpectraRequest::factory()->create(['model_type' => 'image', 'response' => ['output' => [
        ['type' => 'image_generation_call', 'result' => null],
        ['type' => 'image_generation_call', 'result' => base64_encode('second-image')],
        ['type' => 'image_generation_call', 'result' => '[stripped]'],
    ]]]);

    $urls = $this->getJson("/spectra/api/requests/{$request->id}")->assertOk()->json('image_urls');

    expect($urls)->toBe(["/spectra/api/requests/{$request->id}/images/1"])
        ->and($this->get($urls[0])->assertOk()->getContent())->toBe('second-image');
});

it('answers 410 for a video that has expired', function () {
    Gate::define('viewSpectra', fn ($user = null) => true);
    $request = SpectraRequest::factory()->create(['provider' => 'openai', 'model_type' => 'video', 'expires_at' => now()->subHour(), 'response' => ['id' => 'video_123']]);

    $this->getJson("/spectra/api/requests/{$request->id}/video")->assertGone()->assertJsonPath('message', 'Video has expired.');
});

it('returns tag ids as their UUIDs', function () {
    $tag = SpectraTag::findOrCreateByName('feature:search');

    $json = app()->call([app(TagsController::class), '__invoke'], [])->toArray();

    expect($json['tags'][0]['id'])->toBe($tag->id);
});

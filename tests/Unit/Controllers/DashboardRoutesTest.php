<?php

declare(strict_types=1);

/**
 * Malformed ids on the dashboard API answer 404 before any query runs (on
 * PostgreSQL a non-UUID id against a uuid column is an error, not a miss),
 * and the SPA catch-all never swallows an API URL.
 */

use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Spectra\Models\SpectraRequest;

beforeEach(fn () => Gate::define('viewSpectra', fn ($user = null): true => true));

it('answers 404 for a request id that is not a UUID', function (string $uri): void {
    $this->get($uri)->assertNotFound();
})->with([
    'details' => '/spectra/api/requests/not-a-uuid',
    'video' => '/spectra/api/requests/not-a-uuid/video',
    'audio' => '/spectra/api/requests/not-a-uuid/audio',
    'image' => '/spectra/api/requests/not-a-uuid/images/0',
]);

it('answers 404 for an image index that is not a number', function (): void {
    $request = SpectraRequest::factory()->create(['model_type' => 'image']);

    $this->get("/spectra/api/requests/{$request->id}/images/first")->assertNotFound();
});

it('serves a request by its UUID', function (): void {
    $request = SpectraRequest::factory()->create();

    $this->getJson("/spectra/api/requests/{$request->id}")->assertOk()->assertJsonPath('id', $request->id);
});

it('serves the dashboard SPA for its own screens', function (): void {
    $this->get('/spectra/requests')->assertOk();
});

it('serves tts audio inline, and as a download when asked', function (): void {
    Storage::fake('local');
    Storage::disk('local')->put('spectra/req-3/0.wav', 'wav-bytes');
    $request = SpectraRequest::factory()->create(['model_type' => 'tts', 'media_storage_path' => ['spectra/req-3/0.wav']]);

    $inline = $this->get("/spectra/api/requests/{$request->id}/audio")->assertOk();
    $download = $this->get("/spectra/api/requests/{$request->id}/audio/download")->assertOk();

    expect($inline->headers->get('Content-Type'))->toBe('audio/wav')
        ->and($inline->headers->has('Content-Disposition'))->toBeFalse()
        ->and($inline->getContent())->toBe('wav-bytes')
        ->and($download->headers->get('Content-Disposition'))->toStartWith('attachment; filename=');
});

it('refuses a list where a screen filters by one text value', function (string $uri): void {
    $this->getJson("/spectra/api/{$uri}")->assertUnprocessable();
})->with([
    'requests by model' => 'requests?model[]=gpt-4o',
    'requests by tag' => 'requests?tag[]=chat',
    'requests by search' => 'requests?search[]=gpt',
    'traces by search' => 'traces?search[]=gpt',
    'traces by sort column' => 'traces?sort_by[]=cost',
    'conversations by search' => 'conversations?search[]=chat',
    'trackables by search' => 'trackables?search[]=1',
]);

it('refuses a trackable type that is a list', function (string $uri): void {
    $this->getJson("/spectra/api/trackables/view/1{$uri}?type[]=user")->assertJsonValidationErrors('type');
})->with([
    'details' => '',
    'requests by date' => '/requests-by-date',
    'budget' => '/budget',
]);

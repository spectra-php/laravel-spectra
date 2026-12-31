<?php

declare(strict_types=1);

/**
 * The OTLP exporter sends spans with the configured timeout, whatever type
 * the published config hands it, and a custom class of the wrong type is
 * reported by the setting it came from.
 */

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Spectra\Contracts\SpanBuilder;
use Spectra\Integrations\OpenTelemetry\OtlpExporter;
use Spectra\Models\SpectraRequest;
use Spectra\Support\RequestTransformer;

it('exports when the timeout comes from the environment as a string', function (): void {
    Http::fake(['collector.test/*' => Http::response()]);
    config([
        'spectra.integrations.opentelemetry.enabled' => true,
        'spectra.integrations.opentelemetry.timeout' => '5',
    ]);

    $data = resolve(RequestTransformer::class)->transform(SpectraRequest::factory()->make(['id' => 'req-1']));

    resolve(OtlpExporter::class)->setEndpoint('https://collector.test/v1/traces')->export($data);

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://collector.test/v1/traces');
});

it('names the setting when the configured class is of the wrong type', function (string $setting, string $service): void {
    config()->set($setting, stdClass::class);

    expect(fn (): mixed => resolve($service))->toThrow(InvalidArgumentException::class, $setting);
})->with([
    'a span builder' => ['spectra.integrations.opentelemetry.span_builder', SpanBuilder::class],
    'a request transformer' => ['spectra.integrations.request_transformer', RequestTransformer::class],
]);

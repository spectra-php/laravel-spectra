<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\Eloquent\Model;
use Spectra\Models\SpectraAnnotationItem;
use Spectra\Models\SpectraBudget;
use Spectra\Models\SpectraDailyStat;
use Spectra\Models\SpectraDashboard;
use Spectra\Models\SpectraDataset;
use Spectra\Models\SpectraDatasetExample;
use Spectra\Models\SpectraEvalResult;
use Spectra\Models\SpectraEvalRun;
use Spectra\Models\SpectraRequest;
use Spectra\Models\SpectraScore;
use Spectra\Models\SpectraSpan;
use Spectra\Models\SpectraTag;
use Spectra\Support\Tracking\RequestContext;
use Spectra\Support\Tracking\RequestPersister;

/**
 * Every column of a Spectra model can be mass-assigned except its id, which
 * only the package sets.
 */
dataset('models', [
    SpectraAnnotationItem::class,
    SpectraBudget::class,
    SpectraDailyStat::class,
    SpectraDashboard::class,
    SpectraDataset::class,
    SpectraDatasetExample::class,
    SpectraEvalResult::class,
    SpectraEvalRun::class,
    SpectraRequest::class,
    SpectraScore::class,
    SpectraSpan::class,
    SpectraTag::class,
]);

it('leaves an id out of mass assignment', function (string $model): void {
    Model::preventSilentlyDiscardingAttributes(value: false);

    expect((new $model(['id' => 'chosen-by-the-caller']))->getAttribute('id'))->toBeNull();
})->with('models');

it('refuses an id in an app that turned silent discarding off', function (string $model): void {
    expect(fn (): object => new $model(['id' => 'chosen-by-the-caller']))->toThrow(MassAssignmentException::class);
})->with('models');

it('saves a call under the id it was given before it was stored', function (): void {
    $id = '01a2c955-4d6a-7bc6-8337-8ef2578fd2b3';

    $request = resolve(RequestPersister::class)->persist(new RequestContext(['id' => $id, 'provider' => 'openai', 'model' => 'gpt-4.1']));

    expect($request->id)->toBe($id)
        ->and(SpectraRequest::query()->sole()->id)->toBe($id);
});

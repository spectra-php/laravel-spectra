<?php

declare(strict_types=1);

use Spectra\Models\SpectraAnnotationItem;
use Spectra\Models\SpectraBudget;
use Spectra\Models\SpectraDailyStat;
use Spectra\Models\SpectraDashboard;
use Spectra\Models\SpectraDataset;
use Spectra\Models\SpectraDatasetExample;
use Spectra\Models\SpectraEvalResult;
use Spectra\Models\SpectraEvalRun;
use Spectra\Models\SpectraRequest;
use Spectra\Models\SpectraRequestPayload;
use Spectra\Models\SpectraScore;
use Spectra\Models\SpectraSpan;
use Spectra\Models\SpectraTag;

/**
 * Every model's factory stores a row the database accepts without any
 * attributes given, more than once.
 */
it('stores rows from a model factory with no attributes given', function (string $model): void {
    $model::factory()->count(2)->create();

    expect($model::query()->count())->toBe(2);
})->with([
    SpectraAnnotationItem::class,
    SpectraBudget::class,
    SpectraDailyStat::class,
    SpectraDashboard::class,
    SpectraDataset::class,
    SpectraDatasetExample::class,
    SpectraEvalResult::class,
    SpectraEvalRun::class,
    SpectraRequest::class,
    SpectraRequestPayload::class,
    SpectraScore::class,
    SpectraSpan::class,
    SpectraTag::class,
]);

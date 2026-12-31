<?php

declare(strict_types=1);

namespace Spectra\Http\Controllers\Api\Evaluations;

use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Attributes\Controllers\Authorize;
use Spectra\Http\Controllers\Api\BaseApiController;
use Spectra\Models\SpectraDataset;

/**
 * DELETE /api/datasets/{id}/examples/{example}: delete an example. Past runs
 * keep their results for it. Needs the annotateSpectra gate.
 */
#[Authorize(ability: 'annotateSpectra')]
class DeleteDatasetExampleController extends BaseApiController
{
    /**
     * Delete the example.
     */
    public function __invoke(string $id, string $example): JsonResponse
    {
        SpectraDataset::query()->findOrFail($id)->examples()->findOrFail($example)->delete();

        return response()->json(['deleted' => true]);
    }
}

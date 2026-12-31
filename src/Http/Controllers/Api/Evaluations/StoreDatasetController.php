<?php

declare(strict_types=1);

namespace Spectra\Http\Controllers\Api\Evaluations;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Attributes\Controllers\Authorize;
use Illuminate\Validation\Rule;
use Spectra\Http\Controllers\Api\BaseApiController;
use Spectra\Models\SpectraDataset;
use Spectra\Support\Value;

/**
 * POST /api/datasets: create an empty dataset with a `name` and an optional
 * `description`. Needs the annotateSpectra gate.
 */
#[Authorize(ability: 'annotateSpectra')]
class StoreDatasetController extends BaseApiController
{
    /**
     * Create the dataset and answer with its id.
     */
    public function __invoke(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique(SpectraDataset::class, 'name')],
            'description' => ['nullable', 'string', 'max:1000'],
        ], [
            'name.unique' => 'A dataset with this name already exists.',
        ]);

        $dataset = SpectraDataset::query()->create(Value::map($validated));

        return response()->json(['id' => $dataset->id], 201);
    }
}

<?php

declare(strict_types=1);

namespace Spectra\Support\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Spectra\Enums\ModelType;
use Spectra\Models\SpectraRequest;

/**
 * Narrows a dashboard query to the model types of the configured layout
 * (`spectra.dashboard.layout`), so an audio-only or image-only app sees only
 * those requests. An unknown layout logs a warning and filters nothing rather
 * than hiding every row.
 */
trait FiltersByLayout
{
    /**
     * Limit the query to the model types the dashboard layout shows.
     *
     * @param  Builder<SpectraRequest>  $query
     */
    protected function applyLayoutFilter(Builder $query, string $layout): void
    {
        if ($layout === 'full') {
            return;
        }

        $modelTypes = match ($layout) {
            'text', 'embedding' => [ModelType::Text, ModelType::Embedding],
            'image' => [ModelType::Image],
            'video' => [ModelType::Video],
            'audio' => [ModelType::Tts, ModelType::Stt],
            default => null,
        };

        if ($modelTypes === null) {
            Log::warning(
                "Spectra: unknown dashboard layout \"{$layout}\" — no model-type filter applied. Valid values: full, text, embedding, image, video, audio."
            );

            return;
        }

        $query->whereIn('model_type', $modelTypes);
    }
}

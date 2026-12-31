<?php

declare(strict_types=1);

namespace Spectra\Actions\Config;

use Spectra\Data\Responses\DashboardConfigResponse;
use Spectra\Enums\ModelType;
use Spectra\Support\Value;

/**
 * The settings the SPA needs before it renders: the configured layout and the
 * model types it can filter by.
 */
class GetDashboardConfig
{
    /**
     * Get the dashboard layout and the model types the screens can filter by.
     */
    public function __invoke(): DashboardConfigResponse
    {
        $layout = Value::string(config('spectra.dashboard.layout', 'full'));

        $modelTypes = collect(ModelType::cases())->map(fn (ModelType $type): array => [
            'value' => $type->value,
            'label' => $type->label(),
        ])->values();

        return new DashboardConfigResponse(
            layout: $layout,
            model_types: $modelTypes,
        );
    }
}

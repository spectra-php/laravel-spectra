<?php

declare(strict_types=1);

namespace Spectra\Actions\Maintenance;

use Illuminate\Support\Facades\Date;
use Spectra\Data\Responses\MaintenanceStatusResponse;
use Spectra\Models\SpectraDailyStat;
use Spectra\Models\SpectraRequest;
use Spectra\Models\SpectraSpan;
use Spectra\Support\Maintenance\MaintenanceAccess;
use Spectra\Support\Maintenance\MaintenanceHistory;
use Spectra\Support\Maintenance\TableSize;
use Spectra\Support\Tracking\RecordingSwitch;
use Spectra\Support\Value;

/**
 * Everything the maintenance screen shows: access, recording state, stored
 * totals, what a prune with the chosen retention would delete, and the last
 * prune and stats rebuild.
 */
class GetMaintenanceStatus
{
    /**
     * Create a new get maintenance status action instance.
     */
    public function __construct(
        private readonly PreviewPrune $previewPrune,
        private readonly TableSize $tableSize,
    ) {}

    /**
     * Get the maintenance status, previewing a prune with the given retention.
     */
    public function __invoke(int $hours, ?int $statsDays = null): MaintenanceStatusResponse
    {
        $oldest = SpectraRequest::query()->min('created_at');

        return new MaintenanceStatusResponse(
            enabled: MaintenanceAccess::enabled(),
            can_manage: MaintenanceAccess::allowed(),
            recording_paused: RecordingSwitch::isPaused(fresh: true),
            totals: [
                'requests' => $this->tableSize->rows(new SpectraRequest),
                'spans' => PruneEntries::spansTableExists() ? $this->tableSize->rows(new SpectraSpan) : 0,
                'daily_stats' => $this->tableSize->rows(new SpectraDailyStat),
                'oldest_request_at' => $oldest === null ? null : Date::parse(Value::string($oldest))->toIso8601String(),
            ],
            preview: ($this->previewPrune)($hours, $statsDays),
            last_prune: MaintenanceHistory::last(MaintenanceHistory::PRUNE),
            last_rebuild: MaintenanceHistory::last(MaintenanceHistory::REBUILD_STATS),
            pending: [
                'prune' => MaintenanceHistory::isPending(MaintenanceHistory::PRUNE),
                'rebuild_stats' => MaintenanceHistory::isPending(MaintenanceHistory::REBUILD_STATS),
            ],
        );
    }
}

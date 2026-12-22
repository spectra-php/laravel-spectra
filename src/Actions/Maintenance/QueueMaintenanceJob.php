<?php

declare(strict_types=1);

namespace Spectra\Actions\Maintenance;

use Spectra\Jobs\PruneEntriesJob;
use Spectra\Jobs\RebuildStatsJob;
use Spectra\Jobs\RecalculateCostsJob;
use Spectra\Support\Concerns\DispatchesOnSpectraQueue;
use Spectra\Support\Maintenance\MaintenanceHistory;

/**
 * Queues a maintenance job from the dashboard on Spectra's queue connection
 * and queue, and marks its task as pending until the job records its run.
 */
class QueueMaintenanceJob
{
    use DispatchesOnSpectraQueue;

    /**
     * Queue the job and mark its task as pending.
     */
    public function __invoke(PruneEntriesJob|RebuildStatsJob|RecalculateCostsJob $job): void
    {
        // Before dispatching: on the sync driver the job runs right here,
        // records its run and clears the mark again.
        MaintenanceHistory::markPending(match (true) {
            $job instanceof PruneEntriesJob => MaintenanceHistory::PRUNE,
            $job instanceof RebuildStatsJob => MaintenanceHistory::REBUILD_STATS,
            default => MaintenanceHistory::RECALCULATE_COSTS,
        });

        $this->dispatchOnSpectraQueue($job, withDelay: false);
    }
}

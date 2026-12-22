<?php

declare(strict_types=1);

namespace Spectra\Support\Concerns;

/**
 * Dispatches Spectra's own jobs where `spectra.queue` says: its connection,
 * its queue and, for recording jobs, its delay.
 */
trait DispatchesOnSpectraQueue
{
    /**
     * Dispatch the job on the configured connection and queue, after the configured delay unless told not to wait.
     *
     * @param  object  $job  A queued job using Laravel's Queueable trait
     */
    protected function dispatchOnSpectraQueue(object $job, bool $withDelay = true): void
    {
        $pending = dispatch($job);

        if ($connection = config('spectra.queue.connection')) {
            $pending->onConnection($connection);
        }

        if ($queue = config('spectra.queue.queue')) {
            $pending->onQueue($queue);
        }

        if ($withDelay && ($delay = config('spectra.queue.delay'))) {
            $pending->delay($delay);
        }
    }
}

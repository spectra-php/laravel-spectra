<?php

declare(strict_types=1);

namespace Spectra\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Spectra\Support\Tracking\RequestWriter;

/**
 * Saves a tracked request off the request cycle (queue or after-response).
 */
class PersistSpectraRequestJob implements ShouldQueue
{
    use Queueable;

    /**
     * Review queues to put the call's trace in. Not a promoted property: those
     * have no default, and a job queued by an older version needs it to run.
     *
     * @var list<string>
     */
    public array $reviewQueues = [];

    /**
     * Judges that grade the call. Not promoted, for the same reason.
     *
     * @var list<string>
     */
    public array $judges = [];

    /**
     * Create a new persist request job instance.
     *
     * @param  array<string, mixed>  $attributes
     * @param  array<int, string>  $tags
     * @param  list<string>  $reviewQueues
     * @param  list<string>  $judges
     */
    public function __construct(
        public readonly array $attributes,
        public readonly array $tags,
        array $reviewQueues = [],
        array $judges = [],
    ) {
        $this->reviewQueues = [...$reviewQueues];
        $this->judges = [...$judges];
    }

    /**
     * Write the tracked request and its tags through the request writer.
     */
    public function handle(RequestWriter $writer): void
    {
        $writer->write($this->attributes, $this->tags, reviewQueues: $this->reviewQueues, judges: $this->judges);
    }
}

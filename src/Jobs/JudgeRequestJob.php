<?php

declare(strict_types=1);

namespace Spectra\Jobs;

use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Backoff;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Queue\Attributes\UniqueFor;
use Spectra\Support\Judges\JudgeRunner;

/**
 * Has one judge grade one stored call. A provider that is down or busy is
 * tried again; a call already graded is not sent, or paid for, twice.
 */
#[Tries(tries: 3)]
#[Backoff(30, 300)]
#[Timeout(timeout: 120)]
#[UniqueFor(uniqueFor: 3600)]
class JudgeRequestJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /**
     * Create a new judge request job instance.
     */
    public function __construct(
        public readonly string $judge,
        public readonly string $requestId,
    ) {}

    /**
     * Get the id that keeps the same call from being queued twice for a judge.
     */
    public function uniqueId(): string
    {
        return "{$this->judge}|{$this->requestId}";
    }

    /**
     * Grade the call.
     */
    public function handle(JudgeRunner $runner): void
    {
        $runner->run($this->judge, $this->requestId);
    }
}

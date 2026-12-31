<?php

declare(strict_types=1);

namespace Spectra\Support\Judges;

/**
 * What came of sending one call to a judge: its score and reason, or why the
 * call was not graded.
 */
readonly class Judgement
{
    /**
     * Create a new judgement instance.
     *
     * @param  bool  $isPaid  Whether the call was sent to the judge's model
     * @param  string|null  $skipped  Why the call has no grade, null when it has one
     */
    public function __construct(
        public bool|float|string|null $value = null,
        public ?string $reason = null,
        public float $costInCents = 0.0,
        public bool $isPaid = true,
        public ?string $skipped = null,
    ) {}

    /**
     * Create the judgement of a call that was not sent to the judge.
     */
    public static function skipped(string $why): self
    {
        return new self(isPaid: false, skipped: $why);
    }

    /**
     * Create the judgement of a call whose answer from the judge was no grade.
     */
    public static function unreadable(string $why, float $costInCents): self
    {
        return new self(costInCents: $costInCents, skipped: $why);
    }
}

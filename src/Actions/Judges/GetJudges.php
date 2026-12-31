<?php

declare(strict_types=1);

namespace Spectra\Actions\Judges;

use InvalidArgumentException;
use Spectra\Data\JudgeSummary;
use Spectra\Support\Judges\Judge;
use Spectra\Support\Judges\JudgeRunner;
use Spectra\Support\Judges\Judges;
use Spectra\Support\Judges\JudgeSpend;

/**
 * The judges of `spectra.judges`, with what each did and spent today.
 */
class GetJudges
{
    /**
     * Create a new get judges action instance.
     */
    public function __construct(
        private readonly Judges $judges,
        private readonly JudgeRunner $runner,
        private readonly JudgeSpend $spend,
    ) {}

    /**
     * Get every judge.
     *
     * @return list<JudgeSummary>
     *
     * @throws InvalidArgumentException when a judge's config has a mistake
     */
    public function __invoke(): array
    {
        $judges = array_values($this->judges->all());

        if ($judges === []) {
            return [];
        }

        // The query needs the prompt columns, and a missing migration is a reason shown below.
        $today = rescue(fn (): array => $this->spend->ofToday($judges), [], report: false);

        return array_map(fn (Judge $judge): JudgeSummary => $this->summarize($judge, $today[$judge->name] ?? ['calls' => 0, 'cost_in_cents' => 0.0]), $judges);
    }

    /**
     * Build the summary of one judge.
     *
     * @param  array{calls: int, cost_in_cents: float}  $today
     */
    private function summarize(Judge $judge, array $today): JudgeSummary
    {
        return new JudgeSummary(
            name: $judge->name,
            provider: $judge->provider,
            model: $judge->model,
            question: $judge->question,
            score: $judge->score->name,
            sample: $judge->calls->sample,
            filter: $judge->calls->criteria,
            calls_today: $today['calls'],
            spent_today_in_cents: $today['cost_in_cents'],
            daily_limit_in_cents: $judge->dailyLimit,
            has_reached_limit: $this->runner->hasReachedLimit($judge, $today['cost_in_cents']),
            unavailable_reason: $this->runner->unavailableReason($judge),
        );
    }
}

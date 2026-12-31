<?php

declare(strict_types=1);

namespace Spectra\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Spectra\Exceptions\JudgeFailedException;
use Spectra\Models\SpectraRequest;
use Spectra\Support\Judges\Judge;
use Spectra\Support\Judges\Judgement;
use Spectra\Support\Judges\JudgeRunner;
use Spectra\Support\Judges\Judges;
use Spectra\Support\Judges\JudgeSpend;
use Spectra\Support\Value;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Has a judge from `spectra.judges` grade recent calls it hasn't graded yet:
 * to try its question before it grades live answers, or to grade answers
 * recorded before it was added. Its calls are real, and count towards its
 * daily limit, also with --preview.
 */
#[AsCommand(name: 'spectra:judge')]
#[Description(description: 'Have a judge grade recent answers')]
#[Signature(signature: 'spectra:judge
                            {judge : The name of a judge in spectra.judges}
                            {--limit=10 : Grade at most this many answers}
                            {--preview : Show the grades without saving them; the calls are still paid for}')]
class JudgeCommand extends Command
{
    /** Stored calls looked at to find enough that have a message and a reply. */
    protected const MAX_CANDIDATES = 1_000;

    /**
     * Grade the answers and print each grade.
     */
    public function handle(Judges $judges, JudgeRunner $runner, JudgeSpend $spend): int
    {
        $validator = Validator::make($this->options(), ['limit' => ['required', 'integer', 'min:1']]);

        if ($validator->fails()) {
            $this->components->error($validator->errors()->first());

            return self::FAILURE;
        }

        try {
            $judge = $judges->all()[$this->argument('judge')] ?? null;
        } catch (InvalidArgumentException $invalidArgumentException) {
            $this->components->error($invalidArgumentException->getMessage());

            return self::FAILURE;
        }

        if ($judge === null) {
            $this->components->error("There is no Spectra judge [{$this->argument('judge')}]. Add it under spectra.judges.");

            return self::FAILURE;
        }

        $unavailable = $runner->unavailableReason($judge);

        if ($unavailable !== null) {
            $this->components->error($unavailable);

            return self::FAILURE;
        }

        $limit = Value::int($this->option('limit'));

        $this->components->info("Grading up to {$limit} answers with {$judge->model}. These are real calls, and you pay for them.");

        return $this->gradeAnswers($judge, $limit, $judges, $runner, $spend);
    }

    /**
     * Grade the newest answers until the limit, and print a table of the grades.
     */
    protected function gradeAnswers(Judge $judge, int $limit, Judges $judges, JudgeRunner $runner, JudgeSpend $spend): int
    {
        $rows = [];
        $costInCents = 0.0;
        $exitCode = self::SUCCESS;
        $hasStopped = false;

        foreach ($judges->ungraded($judge, self::MAX_CANDIDATES) as $id) {
            if (count($rows) >= $limit) {
                break;
            }

            if ($runner->hasReachedLimit($judge, $spend->today($judge))) {
                $this->components->warn('The judge reached its daily limit.');
                $hasStopped = true;

                break;
            }

            $call = SpectraRequest::query()->find($id);

            if (! $call instanceof SpectraRequest) {
                continue;
            }

            try {
                $judgement = $runner->grade($judge, $call, save: ! $this->option('preview'));
            } catch (JudgeFailedException $judgeFailedException) {
                $this->components->error($judgeFailedException->getMessage());
                $exitCode = self::FAILURE;
                $hasStopped = true;

                break;
            }

            // Only a call that was sent to the judge counts: most others have no text stored.
            if ($judgement->isPaid) {
                $rows[] = [$id, $this->describe($judgement), $judgement->reason ?? $judgement->skipped, $this->formatCost($judgement->costInCents)];
                $costInCents += $judgement->costInCents;
            }
        }

        if ($rows === []) {
            // What stopped the run was printed already.
            if (! $hasStopped) {
                $this->components->info('No answer was graded: none of the matching calls is new to this judge and has its message and reply stored.');
            }

            return $exitCode;
        }

        $this->table(['Call', $judge->score->name, 'Reason', 'Cost'], $rows);
        $this->line(count($rows).' answers graded for '.$this->formatCost($costInCents).($this->option('preview') ? ', not saved.' : '.'));

        return $exitCode;
    }

    /**
     * Describe a judgement's value for the table.
     */
    protected function describe(Judgement $judgement): string
    {
        return match (true) {
            $judgement->value === null => '—',
            is_bool($judgement->value) => $judgement->value ? 'yes' : 'no',
            default => Str::limit((string) $judgement->value, 40),
        };
    }

    /**
     * Format a cost, which is often a fraction of a cent.
     */
    protected function formatCost(float $costInCents): string
    {
        return Value::string(config('spectra.costs.currency_symbol', '$')).number_format($costInCents / 100, 5);
    }
}

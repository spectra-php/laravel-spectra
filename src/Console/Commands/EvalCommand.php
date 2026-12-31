<?php

declare(strict_types=1);

namespace Spectra\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;
use Spectra\Enums\ScoreType;
use Spectra\Evaluations\Evaluation;
use Spectra\Models\SpectraEvalResult;
use Spectra\Support\Evaluations\EvaluationRunner;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Runs an evaluation class over its dataset and prints each scorer's result.
 * The run, with every example's output and scores, shows on the dashboard's
 * Evals screen.
 */
#[AsCommand(name: 'spectra:eval')]
#[Description(description: 'Run an evaluation over its dataset')]
#[Signature(signature: 'spectra:eval
                            {evaluation : The evaluation class, or its name in App\\Evals}
                            {--limit= : Run only the first N examples}')]
class EvalCommand extends Command
{
    /**
     * Run the evaluation and print its summary.
     */
    public function handle(EvaluationRunner $runner): int
    {
        $class = $this->resolveClass($this->argument('evaluation'));

        if ($class === null) {
            $this->components->error("No evaluation [{$this->argument('evaluation')}]. Pass a class that extends ".Evaluation::class.', or its name in App\\Evals.');

            return self::FAILURE;
        }

        $validator = Validator::make($this->options(), ['limit' => ['nullable', 'integer', 'min:1']]);

        if ($validator->fails()) {
            $this->components->error($validator->errors()->first());

            return self::FAILURE;
        }

        /** @var Evaluation $evaluation */
        $evaluation = $this->laravel->make($class);
        $limit = filled($this->option('limit')) ? (int) $this->option('limit') : null;

        $this->components->info("Running {$evaluation->name()} over {$evaluation->dataset()}.");
        $bar = $this->output->createProgressBar();

        try {
            $run = $runner->run($evaluation, $limit, fn (SpectraEvalResult $result) => $bar->advance());
        } catch (InvalidArgumentException $invalidArgumentException) {
            $this->newLine();
            $this->components->error($invalidArgumentException->getMessage());

            return self::FAILURE;
        }

        $bar->finish();
        $this->newLine(2);

        $this->table(['Score', 'Result', 'Examples'], collect($run->summary ?? [])->map(fn (array $score, string $name): array => [
            $name,
            match (ScoreType::from($score['type'])) {
                ScoreType::Boolean => round(($score['average'] ?? 0) * 100, 1).'% yes',
                ScoreType::Numeric => (string) $score['average'],
                ScoreType::Categorical => collect($score['labels'] ?? [])->map(fn (int $count, string $label): string => "{$label} {$count}")->implode(', '),
            },
            $score['count'],
        ])->values()->all());

        $this->line("{$run->example_count} examples, {$run->error_count} with errors. Run {$run->id}.");

        return self::SUCCESS;
    }

    /**
     * Resolve the evaluation class from a class name, or a name in App\Evals.
     *
     * @return class-string<Evaluation>|null
     */
    protected function resolveClass(string $name): ?string
    {
        foreach ([$name, "App\\Evals\\{$name}"] as $candidate) {
            if (class_exists($candidate) && is_subclass_of($candidate, Evaluation::class)) {
                return $candidate;
            }
        }

        return null;
    }
}

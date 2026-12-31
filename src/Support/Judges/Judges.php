<?php

declare(strict_types=1);

namespace Spectra\Support\Judges;

use Illuminate\Container\Attributes\Singleton;
use Illuminate\Contracts\Database\Query\Builder;
use InvalidArgumentException;
use Spectra\Enums\ModelType;
use Spectra\Enums\ScoreSource;
use Spectra\Jobs\JudgeRequestJob;
use Spectra\Models\SpectraRequest;
use Spectra\Models\SpectraScore;
use Spectra\Support\Concerns\DispatchesOnSpectraQueue;
use Spectra\Support\Playground\PlaygroundClient;
use Spectra\Support\Tracking\RequestContext;
use Spectra\Support\Value;

use function Illuminate\Support\defer;

/**
 * The judges of `spectra.judges`: picks the ones that grade a call as it is
 * recorded, and sends each its own job, so grading never holds up the app.
 */
#[Singleton]
class Judges
{
    use DispatchesOnSpectraQueue;

    /** Calls with one of these tags are never graded: a judge's own, a Playground run and an evaluation's. */
    public const UNGRADED_TAGS = [Judge::TAG, PlaygroundClient::TAG, 'eval'];

    /** Queue drivers that would run the job inside the app's own request. */
    protected const INLINE_DRIVERS = ['sync', 'deferred'];

    /**
     * Get every configured judge, by name.
     *
     * @return array<string, Judge>
     */
    public function all(): array
    {
        $judges = [];

        foreach (Value::array(config('spectra.judges', [])) as $name => $config) {
            throw_unless(is_string($name) && is_array($config), InvalidArgumentException::class, 'Every Spectra judge needs a name as its key and an array of settings.');

            $judges[$name] = Judge::fromConfig($name, Value::map($config));
        }

        return $judges;
    }

    /**
     * Get the names of the judges that grade this call. Decided from the call
     * and the config alone, with no query.
     *
     * @return list<string>
     */
    public function sampling(RequestContext $context, bool $failed): array
    {
        if ($failed || config('spectra.judges', []) === [] || array_intersect($context->tags, self::UNGRADED_TAGS) !== []) {
            return [];
        }

        if (! in_array($context->modelType, [ModelType::Text->value, null], strict: true)) {
            return [];
        }

        $names = [];

        foreach ($this->all() as $judge) {
            if ($judge->calls->samples($context, failed: false)) {
                $names[] = $judge->name;
            }
        }

        return $names;
    }

    /**
     * Get the newest stored calls the judge takes and hasn't graded, newest
     * first. Its `sample` doesn't count here: the caller says how many to grade.
     *
     * @return list<string> their ids
     */
    public function ungraded(Judge $judge, int $limit): array
    {
        $ids = $judge->calls->constrain(SpectraRequest::query())
            ->successful()
            ->where(fn (Builder $type) => $type->where('model_type', ModelType::Text->value)->orWhereNull('model_type'))
            ->whereDoesntHave('tags', fn (Builder $tags) => $tags->whereIn('name', self::UNGRADED_TAGS))
            ->whereNotIn('id', SpectraScore::query()
                ->select('request_id')
                ->whereNotNull('request_id')
                ->where('source', ScoreSource::Model->value)
                ->where('metadata->'.JudgeRunner::METADATA_KEY, $judge->name))
            ->latest()
            ->limit($limit)
            ->pluck('id');

        return array_values(array_map(Value::string(...), $ids->all()));
    }

    /**
     * Send a saved call to a judge, on Spectra's queue. A connection without a
     * worker would run the job on the spot, so there the call is graded once
     * the response is sent, or the command or job has ended.
     */
    public function dispatch(string $judge, string $requestId): void
    {
        $job = new JudgeRequestJob($judge, $requestId);

        if (! $this->runsInline()) {
            $this->dispatchOnSpectraQueue($job, withDelay: false);

            return;
        }

        $grade = function () use ($job): void {
            rescue(fn () => dispatch_sync($job));
        };

        // A web request may save its calls while the app terminates, too late for a deferred callback.
        app()->runningInConsole() ? defer($grade, always: true) : app()->terminating($grade);
    }

    /**
     * Determine if Spectra's queue connection runs a job where it is dispatched.
     */
    protected function runsInline(): bool
    {
        // Null in the config by default, which a default passed to config() would not replace.
        $connection = Value::stringOrNull(config('spectra.queue.connection'));
        $connection ??= Value::string(config('queue.default'));

        return in_array(config("queue.connections.{$connection}.driver"), self::INLINE_DRIVERS, strict: true);
    }
}

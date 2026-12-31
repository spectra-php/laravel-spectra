<?php

declare(strict_types=1);

namespace Spectra\Support\Annotations;

use Illuminate\Container\Attributes\Singleton;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Spectra\Enums\AnnotationStatus;
use Spectra\Enums\ScoreSource;
use Spectra\Models\SpectraAnnotationItem;
use Spectra\Support\Concerns\DetectsMissingTable;
use Spectra\Support\Judges\Judge;
use Spectra\Support\Scoring\ScoreRecorder;
use Spectra\Support\Tracking\RecordingSwitch;
use Spectra\Support\Tracking\RequestContext;
use Spectra\Support\Value;
use Throwable;

/**
 * The review queues of `spectra.annotations.queues`: puts traces in them
 * (sampled as calls are recorded, or added by hand) and saves reviews as
 * Annotation scores on the trace.
 *
 * Until the app runs the annotation migration, nothing is queued and a
 * warning is logged once; tracking is never affected.
 */
#[Singleton]
class AnnotationQueues
{
    use DetectsMissingTable;

    /** Whether the missing table was already reported (bound as a singleton). */
    protected bool $hasWarnedAboutMissingTable = false;

    /** Queue and trace pairs this process already sampled, at most this many. */
    protected const MAX_SAMPLED = 1000;

    /**
     * Queue and trace pairs this process already sampled, so the other calls
     * of a trace don't try to queue it again.
     *
     * @var array<string, true>
     */
    protected array $sampled = [];

    /**
     * Create a new annotation queues instance.
     */
    public function __construct(
        protected ScoreRecorder $scores,
    ) {}

    /**
     * Get every configured queue, by name.
     *
     * @return array<string, AnnotationQueue>
     */
    public function all(): array
    {
        $queues = [];

        foreach (Value::array(config('spectra.annotations.queues', [])) as $name => $config) {
            if (is_string($name) && is_array($config)) {
                $queues[$name] = AnnotationQueue::fromConfig($name, Value::map($config));
            }
        }

        return $queues;
    }

    /**
     * Find the queue with this name, or throw when none is configured under it.
     */
    public function find(string $name): AnnotationQueue
    {
        $queue = $this->all()[$name] ?? null;

        throw_if($queue === null, InvalidArgumentException::class, "There is no Spectra annotation queue [{$name}]. Add it under spectra.annotations.queues.");

        return $queue;
    }

    /**
     * Get the names of the queues that sample this call's trace and haven't
     * been given it yet by this process. Decided from config alone, with no query, so the call
     * can be queued for review when the request itself is written.
     *
     * @return list<string>
     */
    public function sampling(RequestContext $context, bool $failed): array
    {
        // People review the app's answers, not what a judge said about them.
        if (blank($context->traceId) || config('spectra.annotations.queues', []) === [] || Judge::isJudgeCall($context)) {
            return [];
        }

        $names = [];

        foreach ($this->all() as $queue) {
            $key = "{$queue->name}|{$context->traceId}";

            if (! isset($this->sampled[$key]) && $queue->calls->samples($context, $failed)) {
                $this->sampled[$key] = true;
                $names[] = $queue->name;
            }
        }

        // The oldest pairs go first: a trace's calls come close together.
        $this->sampled = array_slice($this->sampled, -self::MAX_SAMPLED, preserve_keys: true);

        return $names;
    }

    /**
     * Put a trace in a queue, once: a trace already there keeps its place
     * and status. Returns whether the trace is in the queue now.
     */
    public function add(string $queue, string $traceId, ?string $requestId = null): bool
    {
        if (! config('spectra.enabled', default: true) || RecordingSwitch::isPaused()) {
            return false;
        }

        try {
            // Behind a savepoint inside the app's own transaction, which
            // PostgreSQL would otherwise refuse to continue after a failure.
            SpectraAnnotationItem::query()->withSavepointIfNeeded(fn () => SpectraAnnotationItem::query()->insertOrIgnore([
                'id' => (string) Str::uuid7(),
                'queue' => $queue,
                'trace_id' => Str::limit($traceId, 64, ''),
                'request_id' => $requestId,
                'status' => AnnotationStatus::Pending->value,
                'created_at' => Date::now(),
            ]));
        } catch (QueryException $e) {
            $this->isMissingTable($e) ? $this->warnAboutMissingTable() : report($e);

            return false;
        } catch (Throwable $e) {
            report($e);

            return false;
        }

        return true;
    }

    /**
     * Save a review: mark the item reviewed by the reviewer, then save each
     * value as an Annotation score on the trace. Returns false, saving
     * nothing, when someone else reviewed or skipped the item first.
     *
     * @param  array<string, mixed>  $values  By score name; empty ones are left out
     */
    public function review(SpectraAnnotationItem $item, array $values, ?string $comment = null, ?Model $reviewer = null): bool
    {
        $queue = $this->find($item->queue);
        $scores = $queue->validate($values);

        throw_if($scores === [] && blank($comment), InvalidArgumentException::class, 'Give at least one score or a comment.');

        // Claimed first, so two reviewers sent the same item never both score it.
        if (! $this->finish($item, AnnotationStatus::Completed, $reviewer, $comment)) {
            return false;
        }

        foreach ($scores as $name => $value) {
            $this->scores->record(
                name: $name,
                value: $value,
                request: $item->request_id,
                traceId: $item->trace_id,
                source: ScoreSource::Annotation,
                author: $reviewer,
                metadata: ['annotation_queue' => $item->queue],
            );
        }

        return true;
    }

    /**
     * Pass over an item; it leaves the pending list. Returns false when
     * someone else reviewed or skipped it first.
     */
    public function skip(SpectraAnnotationItem $item, ?Model $reviewer = null): bool
    {
        return $this->finish($item, AnnotationStatus::Skipped, $reviewer);
    }

    /**
     * Mark the item done with this status, by this reviewer, if it is still
     * pending. Returns whether this call was the one that finished it.
     */
    protected function finish(SpectraAnnotationItem $item, AnnotationStatus $status, ?Model $reviewer, ?string $comment = null): bool
    {
        $values = [
            'status' => $status->value,
            'comment' => filled($comment) ? $comment : null,
            'reviewer_type' => $reviewer?->getMorphClass(),
            'reviewer_id' => $reviewer instanceof Model ? Value::string($reviewer->getKey()) : null,
            'reviewed_at' => Date::now(),
        ];

        $isFinished = SpectraAnnotationItem::query()
            ->whereKey($item->getKey())
            ->where('status', AnnotationStatus::Pending->value)
            ->update($values) === 1;

        if ($isFinished) {
            $item->forceFill([...$values, 'status' => $status])->syncOriginal();
        }

        return $isFinished;
    }

    /**
     * Log once that the annotation table is missing.
     */
    protected function warnAboutMissingTable(): void
    {
        if ($this->hasWarnedAboutMissingTable) {
            return;
        }

        $this->hasWarnedAboutMissingTable = true;

        Log::warning('Spectra: the spectra_annotation_items table does not exist yet, so no trace is queued for review. Run `php artisan spectra:install` to publish and run the new migration.');
    }
}

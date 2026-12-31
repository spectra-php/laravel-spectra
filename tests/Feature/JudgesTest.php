<?php

declare(strict_types=1);

/**
 * Judges: models from spectra.judges that grade the answers an app gives.
 * A sampled call is sent to its judge once saved, and the grade is stored as
 * a Model score on it, within the judge's daily limit and apart from the
 * app's own traces, tags and users.
 */

use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Spectra\Enums\ScoreSource;
use Spectra\Exceptions\JudgeFailedException;
use Spectra\Facades\Spectra;
use Spectra\Jobs\JudgeRequestJob;
use Spectra\Jobs\PersistSpectraRequestJob;
use Spectra\Models\SpectraAnnotationItem;
use Spectra\Models\SpectraRequest;
use Spectra\Models\SpectraScore;
use Spectra\Support\Judges\JudgeRunner;
use Spectra\Support\Judges\Judges;
use Spectra\Support\Tracking\RequestWriter;
use Workbench\App\Models\User;

use function Illuminate\Support\defer;

beforeEach(function (): void {
    config()->set('spectra.api_keys', ['openai' => 'sk-test', 'anthropic' => 'sk-ant-test', 'google' => 'g-test']);
    config()->set('spectra.judges', ['quality' => judgeConfig()]);
    // A queue with a worker; the tests run the queued jobs themselves.
    config()->set('queue.default', 'database');
    Queue::fake();
});

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function judgeConfig(array $overrides = []): array
{
    return [
        'provider' => 'openai',
        'model' => 'gpt-4o-mini',
        'question' => 'Is the reply helpful?',
        'score' => ['name' => 'helpful', 'type' => 'boolean'],
        'sample' => 1,
        ...$overrides,
    ];
}

/**
 * Fake the judge's model answering with this text.
 */
function fakeJudgeAnswer(string $answer): void
{
    Http::fake(['api.openai.com/*' => Http::response([
        'id' => 'chatcmpl-'.Str::random(8),
        'object' => 'chat.completion',
        'model' => 'gpt-4o-mini-2024-07-18',
        'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => $answer], 'finish_reason' => 'stop']],
        'usage' => ['prompt_tokens' => 1000, 'completion_tokens' => 100, 'total_tokens' => 1100],
    ])]);
}

/**
 * Track one answer of the app.
 *
 * @param  array<string, mixed>  $options
 */
function trackAnswer(array $options = [], ?string $reply = 'It shipped today.'): void
{
    Spectra::track('openai', 'gpt-4o', fn (): array => ['choices' => [['message' => ['role' => 'assistant', 'content' => $reply], 'finish_reason' => 'stop']]], [
        'endpoint' => '/v1/chat/completions',
        'request_data' => ['model' => 'gpt-4o', 'messages' => [['role' => 'user', 'content' => 'Where is my order?']]],
        ...$options,
    ]);
}

/**
 * Run the judge jobs queued so far.
 */
function runJudgeJobs(): void
{
    Queue::pushed(JudgeRequestJob::class)->each(fn (JudgeRequestJob $job) => $job->handle(resolve(JudgeRunner::class)));
}

function appCall(): SpectraRequest
{
    return SpectraRequest::query()->whereNull('prompt_name')->sole();
}

function judgeCall(): SpectraRequest
{
    return SpectraRequest::query()->where('prompt_name', 'judge:quality')->sole();
}

describe('grading', function (): void {
    it('saves the grade as a model score on the call, with the reason as its comment', function (): void {
        fakeJudgeAnswer('{"reason": "It says when it shipped.", "score": true}');

        trackAnswer();
        runJudgeJobs();

        $score = SpectraScore::query()->sole();

        expect($score->name)->toBe('helpful')
            ->and($score->displayValue())->toBeTrue()
            ->and($score->comment)->toBe('It says when it shipped.')
            ->and($score->source)->toBe(ScoreSource::Model)
            ->and($score->request_id)->toBe(appCall()->id)
            ->and($score->trace_id)->toBe(appCall()->trace_id)
            ->and($score->metadata['judge'])->toBe('quality')
            ->and($score->metadata['judge_request'])->toBe(judgeCall()->id);

        Http::assertSent(fn (Request $request): bool => Str::contains($request['messages'][0]['content'], ['Is the reply helpful?'])
            && Str::contains($request['messages'][0]['content'], 'Where is my order?')
            && Str::contains($request['messages'][0]['content'], 'It shipped today.'));
    });

    it("saves the value in the score's own type", function (array $score, string $answer, mixed $expected): void {
        config()->set('spectra.judges.quality.score', $score);
        fakeJudgeAnswer($answer);

        trackAnswer();
        runJudgeJobs();

        expect(SpectraScore::query()->sole()->displayValue())->toBe($expected);
    })->with([
        'no' => [['name' => 'helpful', 'type' => 'boolean'], '{"reason": "Vague.", "score": false}', false],
        'number' => [['name' => 'accuracy', 'type' => 'numeric', 'min' => 1, 'max' => 5], '{"reason": "Good.", "score": 4}', 4.0],
        'option in a code fence' => [['name' => 'issue', 'type' => 'categorical', 'options' => ['tone', 'none']], "```json\n{\"reason\": \"Rude.\", \"score\": \"tone\"}\n```", 'tone'],
    ]);

    it('saves no score for an answer that is not a value of it, and does not ask again', function (string $answer): void {
        config()->set('spectra.judges.quality.score', ['name' => 'accuracy', 'type' => 'numeric', 'min' => 1, 'max' => 5]);
        fakeJudgeAnswer($answer);

        trackAnswer();
        runJudgeJobs();

        expect(SpectraScore::query()->count())->toBe(0);
        Http::assertSentCount(1);
    })->with(['out of range' => '{"reason": "Great!", "score": 9}', 'no score' => '{"reason": "Hm."}', 'no JSON' => 'I would say 4.']);

    it('grades with a provider that has another body and reply', function (string $provider, string $model, string $host, array $response): void {
        config()->set('spectra.judges.quality', judgeConfig(['provider' => $provider, 'model' => $model]));
        Http::fake(["{$host}/*" => Http::response($response)]);

        trackAnswer();
        runJudgeJobs();

        expect(SpectraScore::query()->sole()->displayValue())->toBeTrue()
            ->and(judgeCall()->provider)->toBe($provider)
            ->and(judgeCall()->total_cost_in_cents)->toBeGreaterThan(0);
    })->with([
        'anthropic' => ['anthropic', 'claude-haiku-4-5', 'api.anthropic.com', ['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => 'claude-haiku-4-5-20251001', 'content' => [['type' => 'text', 'text' => '{"reason": "Clear.", "score": true}']], 'stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 100, 'output_tokens' => 20]]],
        'google' => ['google', 'gemini-2.5-flash', 'generativelanguage.googleapis.com', ['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => '{"reason": "Clear.", "score": true}']]], 'finishReason' => 'STOP']], 'usageMetadata' => ['promptTokenCount' => 100, 'candidatesTokenCount' => 20, 'totalTokenCount' => 120], 'modelVersion' => 'gemini-2.5-flash']],
    ]);

    it('sends the message and reply as they were stored, with redacted text still masked', function (): void {
        config()->set('spectra.storage.redaction.enabled', value: true);
        fakeJudgeAnswer('{"reason": "Fine.", "score": true}');

        trackAnswer(['request_data' => ['model' => 'gpt-4o', 'messages' => [['role' => 'user', 'content' => 'I am jane@example.com, where is my order?']]]]);
        runJudgeJobs();

        Http::assertSent(fn (Request $request): bool => ! Str::contains($request->body(), 'jane@example.com') && Str::contains($request->body(), 'where is my order?'));
    });

    it("grades an agent's last answer against the user's message, not the tool results after it", function (): void {
        fakeJudgeAnswer('{"reason": "Fine.", "score": true}');

        trackAnswer(['request_data' => ['model' => 'gpt-4o', 'messages' => [
            ['role' => 'user', 'content' => 'Where is my order?'],
            ['role' => 'assistant', 'content' => [['type' => 'tool_use', 'id' => 't1', 'name' => 'find_order', 'input' => []]]],
            ['role' => 'user', 'content' => [['type' => 'tool_result', 'tool_use_id' => 't1', 'content' => 'shipped']]],
        ]]]);
        runJudgeJobs();

        expect(SpectraScore::query()->count())->toBe(1);
        Http::assertSent(fn (Request $request): bool => Str::contains($request->body(), 'Where is my order?'));
    });
});

describe('picking calls', function (): void {
    it('grades only the calls its filter matches', function (array $filter, array $matching, array $other): void {
        config()->set('spectra.judges.quality.filter', $filter);

        trackAnswer($other);
        Queue::assertNotPushed(JudgeRequestJob::class);

        trackAnswer($matching);
        Queue::assertPushed(JudgeRequestJob::class, 1);
    })->with([
        'prompt' => [['prompt_name' => 'support'], ['prompt_name' => 'support'], ['prompt_name' => 'summary']],
        'tag' => [['tag' => ['chat', 'mail']], ['tags' => ['mail']], ['tags' => ['import']]],
    ]);

    it('grades only the configured share of traces', function (): void {
        config()->set('spectra.judges.quality.sample', 0.5);

        foreach (range(1, 200) as $ignored) {
            Spectra::newTrace();
            trackAnswer();
        }

        expect(Queue::pushed(JudgeRequestJob::class)->count())->toBeGreaterThan(60)->toBeLessThan(140);
    });

    it('leaves out calls that hold no answer to grade', function (array $attributes): void {
        SpectraRequest::factory()->create(['id' => $id = (string) Str::uuid7(), 'provider' => 'openai', 'endpoint' => '/v1/chat/completions', 'model_type' => 'text', 'status_code' => 200, ...[
            'request' => ['messages' => [['role' => 'user', 'content' => 'Hi']]],
            'response' => ['choices' => [['message' => ['role' => 'assistant', 'content' => 'Hello']]]],
            ...$attributes,
        ]]);
        Http::fake();

        resolve(JudgeRunner::class)->run('quality', $id);

        Http::assertNothingSent();
    })->with([
        'bodies not stored' => [['request' => null, 'response' => null]],
        'only a tool call' => [['response' => ['choices' => [['message' => ['role' => 'assistant', 'content' => null, 'tool_calls' => [['id' => 'c1', 'type' => 'function', 'function' => ['name' => 'find', 'arguments' => '{}']]]]]]]]],
        'text before a tool call' => [['finish_reason' => 'tool_calls']],
        'a failed call' => [['status_code' => 500]],
    ]);

    it('never grades a failed call, or one of a judge, the Playground or an evaluation', function (array $options): void {
        trackAnswer($options);

        Queue::assertNotPushed(JudgeRequestJob::class);
    })->with([
        'judge' => [['tags' => ['judge']]],
        'playground' => [['tags' => ['playground']]],
        'evaluation' => [['tags' => ['eval']]],
        'embedding' => [['endpoint' => '/v1/embeddings', 'model_type' => 'embedding']],
    ]);

    it("does not queue a judge's own calls for grading or for review", function (): void {
        config()->set('spectra.annotations.queues.review', ['scores' => ['ok' => 'boolean'], 'sample' => 1]);
        fakeJudgeAnswer('{"reason": "Fine.", "score": true}');

        trackAnswer();
        runJudgeJobs();

        Queue::assertPushed(JudgeRequestJob::class, 1);
        expect(SpectraAnnotationItem::query()->sole()->trace_id)->toBe(appCall()->trace_id);
    });
});

describe("keeping the app's numbers apart", function (): void {
    it("records the judge's call in a trace of its own, without the app's tags, user or conversation", function (): void {
        fakeJudgeAnswer('{"reason": "Fine.", "score": true}');
        $user = User::query()->forceCreate(['name' => 'Jane', 'email' => 'jane@example.com', 'password' => 'secret']);
        $this->actingAs($user);
        Spectra::addGlobalTags(['checkout'])->forTrackable($user)->forConversation('chat-1')->withMetadata(['plan' => 'pro']);
        $traceId = Spectra::currentTraceId();

        trackAnswer();
        Spectra::withPrompt('support', '1', fn () => Spectra::withTags(['inner'], runJudgeJobs(...)));

        $call = judgeCall()->load('tags');

        expect($call->trace_id)->not->toBe($traceId)
            ->and($call->parent_span_id)->toBeNull()
            ->and($call->trackable_id)->toBeNull()
            ->and($call->conversation_id)->toBeNull()
            ->and($call->tags->pluck('name')->all())->toBe(['judge'])
            ->and($call->metadata)->not->toHaveKey('plan')
            ->and(Spectra::currentTraceId())->toBe($traceId)
            ->and(Spectra::currentTags())->toBe(['checkout']);
    });
});

describe('spending', function (): void {
    it('stops at the daily limit, and starts again the next day', function (): void {
        // 1000 input tokens × 15 cents/M + 100 output tokens × 60 cents/M = 0.021 cents a grade.
        config()->set('spectra.judges.quality.daily_limit', 0.04);
        fakeJudgeAnswer('{"reason": "Fine.", "score": true}');

        foreach (range(1, 4) as $ignored) {
            trackAnswer();
        }

        runJudgeJobs();

        expect(SpectraScore::query()->count())->toBe(2);

        $this->travel(1)->days();
        runJudgeJobs();

        expect(SpectraScore::query()->count())->toBe(4);
    });

    it("counts the calls that Spectra's queue has not saved yet", function (): void {
        config()->set('spectra.judges.quality.daily_limit', 0.04);
        fakeJudgeAnswer('{"reason": "Fine.", "score": true}');

        foreach (range(1, 4) as $ignored) {
            trackAnswer();
        }

        config()->set('spectra.queue.enabled', value: true);
        runJudgeJobs();

        expect(SpectraRequest::query()->where('prompt_name', 'judge:quality')->count())->toBe(0)
            ->and(SpectraScore::query()->count())->toBe(2);
    });

    it('does not pay again for a call it already graded', function (): void {
        fakeJudgeAnswer('{"reason": "Fine.", "score": true}');

        trackAnswer();
        runJudgeJobs();
        runJudgeJobs();

        Http::assertSentCount(1);
        expect(SpectraScore::query()->count())->toBe(1);
    });

    it('pays for nothing it could not limit or save', function (Closure $break): void {
        Http::fake();
        trackAnswer();
        $break();

        runJudgeJobs();

        Http::assertNothingSent();
    })->with([
        'a model without a price' => [fn () => config()->set('spectra.judges.quality.model', 'gpt-unknown')],
        'costs turned off' => [fn () => config()->set('spectra.costs.enabled', value: false)],
        'no API key' => [fn () => config()->set('spectra.api_keys', [])],
        'no scores table' => [fn () => Schema::drop('spectra_scores')],
        'a judge taken out of the config' => [fn () => config()->set('spectra.judges', [])],
    ]);
});

describe('failures', function (): void {
    it('lets the queue try again when the provider is down or busy', function (int $status): void {
        Http::fake(['api.openai.com/*' => Http::response(['error' => ['message' => 'Try later']], $status)]);
        trackAnswer();

        expect(runJudgeJobs(...))->toThrow(JudgeFailedException::class, 'Try later');
    })->with([429, 503]);

    it('gives up with one warning when the provider refuses the call', function (): void {
        Http::fake(['api.openai.com/*' => Http::response(['error' => ['message' => 'Bad key']], 401)]);
        $log = Log::spy();

        trackAnswer();
        trackAnswer();
        runJudgeJobs();

        expect(SpectraScore::query()->count())->toBe(0);
        $log->shouldHaveReceived('warning')->withArgs(fn (string $message): bool => Str::contains($message, 'Bad key'))->once();
    });

    it("records the call when a judge's config has a typo", function (array $typo): void {
        config()->set('spectra.judges.quality', judgeConfig($typo));

        trackAnswer();

        expect(SpectraRequest::query()->count())->toBe(1)
            ->and(fn (): array => resolve(Judges::class)->all())->toThrow(InvalidArgumentException::class, 'quality');
    })->with([
        'provider' => [['provider' => 'opnai']],
        'model' => [['model' => null]],
        'question' => [['question' => '']],
        'score type' => [['score' => ['name' => 'helpful', 'type' => 'bool']]],
        'score name' => [['score' => ['type' => 'boolean']]],
        'filter' => [['filter' => ['prompt' => 'support']]],
        'sample as a percentage' => [['sample' => 5]],
        'daily limit' => [['daily_limit' => '$1']],
    ]);
});

describe('queueing', function (): void {
    it("queues the judge on Spectra's connection and queue", function (): void {
        config()->set('queue.connections.ai', ['driver' => 'database']);
        config()->set('spectra.queue.connection', 'ai');
        config()->set('spectra.queue.queue', 'spectra');

        trackAnswer();

        Queue::assertPushed(JudgeRequestJob::class, fn (JudgeRequestJob $job): bool => $job->connection === 'ai' && $job->queue === 'spectra');
    });

    it('queues the judge when the queued call is saved', function (): void {
        config()->set('spectra.queue.enabled', value: true);

        trackAnswer();
        Queue::assertNotPushed(JudgeRequestJob::class);

        Queue::pushed(PersistSpectraRequestJob::class)->each(fn (PersistSpectraRequestJob $job) => $job->handle(resolve(RequestWriter::class)));

        Queue::assertPushed(JudgeRequestJob::class, fn (JudgeRequestJob $job): bool => $job->requestId === appCall()->id);
    });

    it('saves a call queued by a version without judges', function (): void {
        // The payload leaves out a property that holds its default, as an older version's does.
        $payload = serialize(new PersistSpectraRequestJob(['id' => (string) Str::uuid7(), 'provider' => 'openai', 'model' => 'gpt-4o'], []));

        unserialize($payload)->handle(resolve(RequestWriter::class));

        expect($payload)->not->toContain('judges')
            ->and(SpectraRequest::query()->count())->toBe(1);
    });

    it('waits until the work is done when the queue has no worker', function (): void {
        config()->set('queue.default', 'sync');
        Queue::fakeExcept(JudgeRequestJob::class);
        fakeJudgeAnswer('{"reason": "Fine.", "score": true}');

        trackAnswer();
        Http::assertNothingSent();

        defer()->invoke();

        expect(SpectraScore::query()->count())->toBe(1);
    });
});

describe('the dashboard', function (): void {
    beforeEach(function (): void {
        Gate::define('viewSpectra', fn ($user = null): true => true);
    });

    it('shows what each judge spent today, and whether it reached its limit', function (): void {
        config()->set('spectra.judges.quality.daily_limit', 5);
        SpectraRequest::factory()->count(2)->create(['prompt_name' => 'judge:quality', 'total_cost_in_cents' => 2.5]);
        SpectraRequest::factory()->create(['prompt_name' => 'judge:quality', 'total_cost_in_cents' => 9, 'created_at' => now()->subDays(2)]);

        $this->getJson('/spectra/api/judges')->assertOk()->assertJsonPath('error', null)->assertJsonPath('judges.0', fn (array $judge): bool => $judge['calls_today'] === 2
            && (float) $judge['spent_today_in_cents'] === 5.0
            && $judge['has_reached_limit']
            && $judge['unavailable_reason'] === null);
    });

    it('says why a judge is not running', function (): void {
        config()->set('spectra.api_keys', []);

        $this->getJson('/spectra/api/judges')->assertOk()->assertJsonPath('judges.0.unavailable_reason', fn (string $reason): bool => Str::contains($reason, 'No API key'));
    });

    it('shows a mistake in the config instead of failing', function (): void {
        config()->set('spectra.judges.quality.provider', 'opnai');

        $this->getJson('/spectra/api/judges')->assertOk()->assertJsonPath('judges', [])->assertJsonPath('error', fn (string $error): bool => Str::contains($error, '[quality] needs a provider'));
    });
});

describe('the spectra:judge command', function (): void {
    beforeEach(function (): void {
        config()->set('spectra.judges.quality.sample', 0);
        fakeJudgeAnswer('{"reason": "Clear answer.", "score": true}');
    });

    it('grades the newest matching calls that have no grade yet', function (): void {
        config()->set('spectra.judges.quality.filter', ['model' => 'gpt-4o', 'prompt_name' => 'support', 'provider' => 'openai', 'tag' => 'chat']);

        foreach (range(1, 3) as $ignored) {
            trackAnswer(['prompt_name' => 'support', 'tags' => ['chat']]);
        }

        trackAnswer(['prompt_name' => 'summary', 'tags' => ['chat']]);

        $this->artisan('spectra:judge', ['judge' => 'quality', '--limit' => 2])->expectsOutputToContain('Clear answer.')->assertSuccessful();
        expect(SpectraScore::query()->count())->toBe(2);

        $this->artisan('spectra:judge', ['judge' => 'quality'])->assertSuccessful();
        expect(SpectraScore::query()->distinct()->count('request_id'))->toBe(3);
    });

    it('shows the grades without saving them in a preview', function (): void {
        trackAnswer();

        $this->artisan('spectra:judge', ['judge' => 'quality', '--preview' => true])->expectsOutputToContain('not saved')->assertSuccessful();

        expect(SpectraScore::query()->count())->toBe(0);
    });

    it('fails for a judge that can not run', function (array $arguments, array $config): void {
        config()->set($config);
        trackAnswer();

        $this->artisan('spectra:judge', $arguments)->assertFailed();

        Http::assertNothingSent();
    })->with([
        'unknown judge' => [['judge' => 'nope'], []],
        'no key' => [['judge' => 'quality'], ['spectra.api_keys' => []]],
        'bad limit' => [['judge' => 'quality', '--limit' => 'all'], []],
    ]);

    it('stops at the first call the provider refuses', function (): void {
        Http::swap(new Factory);
        Http::fake(['api.openai.com/*' => Http::response(['error' => ['message' => 'Bad key']], 401)]);
        trackAnswer();
        trackAnswer();

        $this->artisan('spectra:judge', ['judge' => 'quality'])->expectsOutputToContain('Bad key')->assertFailed();

        Http::assertSentCount(1);
    });
});

<?php

declare(strict_types=1);

namespace Spectra\Support\Judges;

use Illuminate\Support\Str;
use InvalidArgumentException;
use Spectra\Support\Chat\ProviderChatClient;
use Spectra\Support\Scoring\ScoreDefinition;
use Spectra\Support\Tracking\CallFilter;
use Spectra\Support\Tracking\RequestContext;
use Spectra\Support\Value;

/**
 * One judge from `spectra.judges`: the model that grades answers, the question
 * it answers about each, the score it gives, which calls it takes, and the
 * most it may spend a day.
 */
readonly class Judge
{
    /** The tag on every call a judge makes. */
    public const TAG = 'judge';

    /** Starts the prompt name of a judge's calls, so its spend can be summed and its wordings compared. */
    public const PROMPT_PREFIX = 'judge:';

    /** What a judge may spend a day when its config doesn't say, in cents. */
    public const DEFAULT_DAILY_LIMIT = 100.0;

    /** Longest name: with the prefix it has to fit the 100-character prompt name column. */
    protected const MAX_NAME_LENGTH = 90;

    /** A judge only grades successful calls, so it can't filter by `failed`. */
    protected const FILTER_KEYS = ['provider', 'model', 'prompt_name', 'prompt_version', 'tag', 'origin'];

    /**
     * Create a new judge instance.
     *
     * @param  float  $dailyLimit  In cents
     */
    public function __construct(
        public string $name,
        public string $provider,
        public string $model,
        public string $question,
        public ScoreDefinition $score,
        public CallFilter $calls,
        public float $dailyLimit = self::DEFAULT_DAILY_LIMIT,
    ) {}

    /**
     * Build a judge from its config entry, failing loudly on a typo.
     *
     * @param  array<string, mixed>  $config
     */
    public static function fromConfig(string $name, array $config): self
    {
        $owner = "Spectra judge [{$name}]";
        $providers = array_keys(ProviderChatClient::CHAT_ENDPOINTS);
        $provider = Value::string($config['provider'] ?? '');
        $model = Value::string($config['model'] ?? '');
        $question = Value::string($config['question'] ?? '');
        $score = Value::map($config['score'] ?? []);
        $scoreName = Value::string($score['name'] ?? '');
        $sample = $config['sample'] ?? 0;
        $dailyLimit = $config['daily_limit'] ?? self::DEFAULT_DAILY_LIMIT;

        throw_if(Str::length($name) > self::MAX_NAME_LENGTH, InvalidArgumentException::class, "The {$owner} needs a name of at most ".self::MAX_NAME_LENGTH.' characters.');
        throw_unless(in_array($provider, $providers, strict: true), InvalidArgumentException::class, "The {$owner} needs a provider: ".implode(', ', $providers).'.');
        throw_if(blank($model), InvalidArgumentException::class, "The {$owner} needs a model.");
        throw_if(blank($question), InvalidArgumentException::class, "The {$owner} needs a question to answer about each reply.");
        throw_if(blank($scoreName), InvalidArgumentException::class, "The {$owner} needs a score with a name and a type.");
        // Clamped like a review queue's, a percentage (5 for 5%) would grade, and bill, every call.
        throw_unless(is_numeric($sample) && $sample >= 0 && $sample <= 1, InvalidArgumentException::class, "The {$owner} needs a sample from 0 to 1.");
        throw_unless(is_numeric($dailyLimit) && $dailyLimit >= 0, InvalidArgumentException::class, "The {$owner} needs a daily limit in cents.");

        return new self(
            name: $name,
            provider: $provider,
            model: $model,
            question: $question,
            score: ScoreDefinition::fromConfig($scoreName, $score, $owner),
            calls: CallFilter::fromConfig(self::PROMPT_PREFIX.$name, $config, $owner, self::FILTER_KEYS),
            dailyLimit: (float) $dailyLimit,
        );
    }

    /**
     * Determine if the call is one a judge made.
     */
    public static function isJudgeCall(RequestContext $context): bool
    {
        return in_array(self::TAG, $context->tags, strict: true) && Str::startsWith((string) $context->promptName, self::PROMPT_PREFIX);
    }

    /**
     * Get the prompt name the judge's calls are recorded under.
     */
    public function promptName(): string
    {
        return self::PROMPT_PREFIX.$this->name;
    }

    /**
     * Get the prompt version of the judge's calls, which changes with its
     * question or score, so the Prompts screen compares the wordings.
     */
    public function promptVersion(): string
    {
        return Str::substr(hash('sha256', serialize([$this->question, $this->score->toArray()])), 0, 8);
    }
}

<?php

declare(strict_types=1);

namespace Spectra\Data;

use Illuminate\Support\Collection;
use Spectra\Models\SpectraRequest;
use Spectra\Support\Value;

/**
 * One provider's usage for a trackable: requests, tokens, media and audio
 * usage, and the cost of successful requests.
 */
readonly class UsageByProvider extends DataTransferObject
{
    /**
     * Create a new usage by provider instance.
     */
    public function __construct(
        public ?string $provider,
        public int $requests,
        public int $tokens,
        public int $images,
        public int $videos,
        public int $tts_characters,
        public float $audio_duration,
        public float $cost,
    ) {}

    /**
     * Build one row per provider from a trackable's per-provider aggregate rows.
     *
     * @param  Collection<int, SpectraRequest>  $items
     * @return Collection<int, self>
     */
    public static function fromCollection(Collection $items): Collection
    {
        return $items->map(fn (SpectraRequest $item): UsageByProvider => new self(
            provider: $item->provider,
            requests: Value::int($item->requests),
            tokens: Value::int($item->tokens_sum),
            images: Value::int($item->images_sum),
            videos: Value::int($item->videos_sum),
            tts_characters: Value::int($item->tts_characters_sum),
            audio_duration: Value::float($item->audio_duration_sum),
            cost: Value::float($item->cost),
        ));
    }
}

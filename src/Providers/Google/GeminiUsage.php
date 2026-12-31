<?php

declare(strict_types=1);

namespace Spectra\Providers\Google;

use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Spectra\Data\TokenMetrics;
use Spectra\Enums\PricingTier;
use Spectra\Support\Payload;
use Spectra\Support\Value;

/**
 * Reads the parts of a Gemini API response that decide its cost.
 *
 * `usageMetadata` reports thinking tokens (`thoughtsTokenCount`) and tool-use
 * prompt tokens (`toolUsePromptTokenCount`) BESIDE the prompt and candidate
 * counts: `totalTokenCount` = prompt + tool-use prompt + thoughts +
 * candidates. Both are billed (thinking at the output rate, tool-use prompt
 * at the input rate), so they are added to the totals TokenMetrics expects.
 * `cachedContentTokenCount` is already inside `promptTokenCount`.
 */
final class GeminiUsage
{
    /**
     * Get the token totals of a Gemini `usageMetadata` object.
     *
     * @param  array<string, mixed>  $usageMetadata
     */
    public static function tokens(array $usageMetadata): TokenMetrics
    {
        $thoughts = self::int($usageMetadata, 'thoughtsTokenCount');
        $cached = self::int($usageMetadata, 'cachedContentTokenCount');

        // Audio input has its own (higher) price; only the uncached part of
        // it is billed at that rate, cache reads bill at the cache rate.
        $audioInput = max(0,
            self::modality($usageMetadata['promptTokensDetails'] ?? null, 'AUDIO')
            - self::modality($usageMetadata['cacheTokensDetails'] ?? null, 'AUDIO')
        );

        return new TokenMetrics(
            promptTokens: self::int($usageMetadata, 'promptTokenCount') + self::int($usageMetadata, 'toolUsePromptTokenCount'),
            completionTokens: self::int($usageMetadata, 'candidatesTokenCount') + $thoughts,
            cachedTokens: $cached,
            reasoningTokens: $thoughts,
            audioInputTokens: $audioInput,
            audioOutputTokens: self::modality($usageMetadata['candidatesTokensDetails'] ?? null, 'AUDIO'),
            imageOutputTokens: self::modality($usageMetadata['candidatesTokensDetails'] ?? null, 'IMAGE'),
        );
    }

    /**
     * Get the usage metadata of a response, or an empty array.
     *
     * @param  array<string, mixed>  $response
     * @return array<string, mixed>
     */
    public static function metadata(array $response): array
    {
        return Value::map($response['usageMetadata'] ?? null);
    }

    /**
     * Map a Gemini service tier (`flex`, `PRIORITY`, `SERVICE_TIER_STANDARD`,
     * `unspecified`, ...) to a PricingTier value.
     */
    public static function pricingTier(mixed $serviceTier): ?string
    {
        if (blank($serviceTier)) {
            return null;
        }

        $tier = Str::of(Value::string($serviceTier))->replaceMatches('/^SERVICE_TIER_/i', '')->lower()->toString();

        return match ($tier) {
            'flex' => PricingTier::Flex->value,
            'priority' => PricingTier::Priority->value,
            // "Unspecified" is documented as the default tier, which is standard.
            'standard', 'unspecified', 'default' => PricingTier::Standard->value,
            default => null,
        };
    }

    /**
     * Count the grounding used by the response, keyed like Metrics::$toolCalls.
     *
     * Search grounding is billed per search query on Gemini 3 and newer, and
     * per grounded prompt on Gemini 2.5, after a free allowance (per day or
     * per month) that a single response can't see. So it is counted here but
     * deliberately has no price in the catalog.
     *
     * @param  array<string, mixed>  $response
     * @return array<string, int>
     */
    public static function groundingCalls(array $response): array
    {
        $search = 0;
        $maps = 0;

        foreach (Value::maps($response['candidates'] ?? null) as $candidate) {
            $grounding = is_array($candidate['groundingMetadata'] ?? null) ? $candidate['groundingMetadata'] : null;

            if ($grounding === null) {
                continue;
            }

            $queries = is_array($grounding['webSearchQueries'] ?? null) ? count($grounding['webSearchQueries']) : 0;
            $chunks = is_array($grounding['groundingChunks'] ?? null) ? $grounding['groundingChunks'] : [];

            $hasWeb = $queries > 0 || isset($grounding['searchEntryPoint'])
                || collect($chunks)->contains(fn (mixed $chunk): bool => is_array($chunk) && isset($chunk['web']));

            $search += $queries > 0 ? $queries : ($hasWeb ? 1 : 0);

            if (collect($chunks)->contains(fn (mixed $chunk): bool => is_array($chunk) && isset($chunk['maps']))) {
                $maps++;
            }
        }

        return collect(['google_search' => $search, 'google_maps' => $maps])->filter()->all();
    }

    /**
     * Sum the tokens of one modality in a `*TokensDetails` list.
     */
    public static function modality(mixed $details, string $modality): int
    {
        if (! is_array($details)) {
            return 0;
        }

        $total = 0;

        foreach ($details as $detail) {
            if (is_array($detail) && Str::upper(Value::string($detail['modality'] ?? '')) === $modality) {
                $total += Payload::int($detail['tokenCount'] ?? null);
            }
        }

        return $total;
    }

    /**
     * Fold a streamed `:streamGenerateContent` JSON array into one response.
     *
     * Each element carries a slice of the candidate's parts; usage, model
     * version and response id are cumulative, so the last element's win.
     * Adjacent text slices are joined back into one part.
     *
     * @param  array<mixed>  $chunks
     * @return array<string, mixed>
     */
    public static function mergeChunks(array $chunks): array
    {
        $chunks = Value::maps($chunks);

        if ($chunks === []) {
            return [];
        }

        $merged = [];
        $parts = [];
        $candidate = [];

        foreach ($chunks as $chunk) {
            foreach (['usageMetadata', 'modelVersion', 'responseId', 'promptFeedback'] as $key) {
                if (isset($chunk[$key])) {
                    $merged[$key] = $chunk[$key];
                }
            }

            $first = Value::get($chunk, 'candidates', 0);

            if (! is_array($first)) {
                continue;
            }

            foreach (Value::array(Value::get($first, 'content', 'parts')) as $part) {
                $parts = self::appendPart($parts, $part);
            }

            $candidate = array_replace($candidate, Arr::except($first, 'content'));
            $candidate['content'] = ['role' => Value::get($first, 'content', 'role') ?? Value::get($candidate, 'content', 'role') ?? 'model'];
        }

        if ($candidate !== [] || $parts !== []) {
            $candidate['content'] = array_merge(Value::array($candidate['content'] ?? null), ['parts' => $parts]);
            $merged['candidates'] = [$candidate];
        }

        return $merged;
    }

    /**
     * Determine if a decoded body is a streamed array of response chunks.
     */
    public static function isChunkList(mixed $data): bool
    {
        return is_array($data) && $data !== [] && array_is_list($data) && is_array($data[0])
            && (isset($data[0]['candidates']) || isset($data[0]['usageMetadata']) || isset($data[0]['modelVersion']));
    }

    /**
     * Append a streamed part, joining it to the previous part when both are plain text.
     *
     * @param  list<mixed>  $parts
     * @return list<mixed>
     */
    private static function appendPart(array $parts, mixed $part): array
    {
        $last = array_pop($parts);

        $isPlainText = static fn (mixed $streamedPart): bool => is_array($streamedPart) && is_string($streamedPart['text'] ?? null)
            && Arr::except($streamedPart, ['text', 'thought', 'thoughtSignature']) === [];

        if (is_array($last) && is_array($part) && $isPlainText($part) && $isPlainText($last)
            && (bool) ($last['thought'] ?? false) === (bool) ($part['thought'] ?? false)) {
            $last['text'] = Value::string($last['text']).Value::string($part['text']);

            if (isset($part['thoughtSignature'])) {
                $last['thoughtSignature'] = $part['thoughtSignature'];
            }

            $part = $last;
        } elseif ($last !== null) {
            $parts[] = $last;
        }

        $parts[] = $part;

        return $parts;
    }

    /**
     * Get a numeric usage field as an integer, or zero.
     *
     * @param  array<string, mixed>  $data
     */
    private static function int(array $data, string $key): int
    {
        return Payload::int($data[$key] ?? null);
    }
}

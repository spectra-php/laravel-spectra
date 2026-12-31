<?php

declare(strict_types=1);

namespace Spectra\Providers\Cohere\Streaming;

use Spectra\Providers\Cohere\Handlers\ChatHandler;
use Spectra\Support\Tracking\StreamHandler;
use Spectra\Support\Value;

/**
 * Cohere v2 chat stream.
 *
 * Events: `message-start` (id), `content-delta` (text in
 * `delta.message.content.text`; reasoning arrives as `.thinking` and is not
 * collected), and `message-end` (`delta.finish_reason` and `delta.usage`).
 * The model is not repeated in the stream, so it comes from the request.
 */
class ChatStreaming extends StreamHandler
{
    /**
     * Get the answer text of a Cohere `content-delta` event.
     *
     * @param  array<string, mixed>  $data
     */
    public function text(array $data): ?string
    {
        if (($data['type'] ?? null) !== 'content-delta') {
            return null;
        }

        $text = Value::get($data, 'delta', 'message', 'content', 'text');

        return is_string($text) ? $text : null;
    }

    /**
     * Merge the billed tokens of a Cohere `message-end` event into the usage.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $currentUsage
     * @return array<string, mixed>
     */
    public function usage(array $data, array $currentUsage): array
    {
        $usage = Value::get($data, 'delta', 'usage');

        if (($data['type'] ?? null) !== 'message-end' || ! is_array($usage)) {
            return $currentUsage;
        }

        return array_merge($currentUsage, ChatHandler::tokensFromUsage(Value::map($usage))->toUsageArray());
    }

    /**
     * Get the finish reason of a Cohere `message-end` event.
     *
     * @param  array<string, mixed>  $data
     */
    public function finishReason(array $data): ?string
    {
        if (($data['type'] ?? null) !== 'message-end') {
            return null;
        }

        $reason = Value::get($data, 'delta', 'finish_reason');

        return is_string($reason) ? $reason : null;
    }

    /**
     * Get the response id of a Cohere `message-start` event.
     *
     * @param  array<string, mixed>  $data
     * @return array{model?: string|null, id?: string|null}|null
     */
    public function model(array $data): ?array
    {
        if (($data['type'] ?? null) !== 'message-start' || ! is_string($data['id'] ?? null)) {
            return null;
        }

        return ['id' => $data['id']];
    }
}

<?php

declare(strict_types=1);

namespace Spectra\Data;

/**
 * What a provider answered to a chat call Spectra sent itself, and what
 * tracking recorded for it. `request_id` is null when the call isn't stored.
 */
readonly class ChatResult extends DataTransferObject
{
    /**
     * Create a new chat result instance.
     *
     * @param  array<string, mixed>|null  $response
     */
    public function __construct(
        public bool $succeeded,
        public ?int $status_code,
        public ?string $error_type,
        public ?string $error_message,
        public ?string $reply,
        public ?array $response,
        public string $model,
        public ?string $finish_reason,
        public bool $has_tool_calls,
        public int $prompt_tokens,
        public int $completion_tokens,
        public float $total_cost_in_cents,
        public ?int $latency_ms,
        public ?string $request_id,
    ) {}
}

<?php

declare(strict_types=1);

namespace Spectra\Providers\Perplexity\Handlers;

use Spectra\Concerns\MatchesParametricEndpoints;

/**
 * Background agent runs: `GET /v1/agent/{id}` (polling, or resuming the
 * stream with `?stream=true`) and `POST /v1/agent/{id}/cancel`.
 *
 * The run is recorded when a poll returns it in a final state. Every poll
 * carries the same response id, so repeated polls update one row. Fetching a
 * stored response that did not run in the background is not recorded again:
 * its original request already was.
 *
 * The recorded latency is the poll's, because `completed_at` always equals
 * `created_at` and can't tell how long the run took.
 */
class BackgroundAgentHandler extends AgentHandler
{
    use MatchesParametricEndpoints;

    /**
     * Get the background run poll and cancel endpoint paths.
     */
    public function endpoints(): array
    {
        return [
            '/v1/agent/{id}',
            '/v1/agent/{id}/cancel',
            '/v1/responses/{id}',
            '/v1/responses/{id}/cancel',
        ];
    }

    /**
     * Determine if the poll should not be recorded: not a background run, or still pending.
     *
     * @param  array<string, mixed>  $responseData
     */
    public function shouldSkipResponse(array $responseData): bool
    {
        return ($responseData['background'] ?? false) !== true || parent::shouldSkipResponse($responseData);
    }

    /**
     * Determine if the body alone identifies a background run, which it never does.
     *
     * Without an endpoint every agent response would look like a poll.
     *
     * @param  array<string, mixed>  $data
     */
    public function matchesResponse(array $data): bool
    {
        return false;
    }
}

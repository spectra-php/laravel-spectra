<?php

declare(strict_types=1);

namespace Spectra\Http\Controllers\Api;

use Illuminate\Http\Request;
use Spectra\Actions\Conversations\FormatConversationsList;
use Spectra\Actions\Conversations\GetConversationsSummary;
use Spectra\Actions\Conversations\GetFilteredConversations;
use Spectra\Actions\Requests\GetAvailableFilters;
use Spectra\Data\Responses\ConversationsResponse;
use Spectra\Support\DateRange;
use Spectra\Support\Query\TraceSchema;

/**
 * GET /api/conversations: the conversations screen, one filtered and sorted
 * page of conversations with their totals and the filter options.
 */
class ConversationsController extends BaseApiController
{
    /**
     * Get a filtered, sorted page of conversations with their summary and filter options.
     */
    public function __invoke(
        Request $request,
        GetFilteredConversations $getFilteredConversations,
        GetConversationsSummary $getConversationsSummary,
        GetAvailableFilters $getAvailableFilters,
        FormatConversationsList $formatConversationsList,
        TraceSchema $traceSchema,
    ): ConversationsResponse {
        $request->validate([
            'model' => ['nullable', 'string'],
            'search' => ['nullable', 'string'],
            'sort_by' => ['nullable', 'string'],
            'tag' => ['nullable', 'string'],
            'trace_id' => ['nullable', 'string'],
        ]);

        $filters = $getAvailableFilters();

        if (! $traceSchema->hasTraceColumns()) {
            return ConversationsResponse::unmigrated($filters);
        }

        $dateRange = DateRange::fromRequest($request);
        $page = $getFilteredConversations($request, $dateRange);
        $paginated = $page->paginator;

        return new ConversationsResponse(
            data: $formatConversationsList($paginated),
            current_page: $paginated->currentPage(),
            last_page: $paginated->lastPage(),
            total: $paginated->total(),
            summary: $getConversationsSummary($request, $dateRange),
            available_tags: $filters->tags,
            available_finish_reasons: $filters->finish_reasons,
            available_reasoning_efforts: $filters->reasoning_efforts,
            available_trackable_types: $filters->trackable_types,
            total_is_estimate: $page->totalIsEstimate,
        );
    }
}

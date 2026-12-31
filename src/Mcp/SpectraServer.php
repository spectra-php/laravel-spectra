<?php

declare(strict_types=1);

namespace Spectra\Mcp;

use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Contracts\Transport;
use Spectra\Mcp\Tools\GetConversationTool;
use Spectra\Mcp\Tools\GetCostsTool;
use Spectra\Mcp\Tools\GetErrorsTool;
use Spectra\Mcp\Tools\GetOverviewTool;
use Spectra\Mcp\Tools\GetRequestTool;
use Spectra\Mcp\Tools\GetTraceTool;
use Spectra\Mcp\Tools\GetTrackableTool;
use Spectra\Mcp\Tools\SearchRequestsTool;
use Spectra\Support\DashboardAssets;

/**
 * The MCP server a coding agent uses to read what Spectra recorded: the AI
 * calls the app made, with their prompts and replies, traces, conversations,
 * costs and errors. Every tool only reads, and every tool needs the
 * `viewSpectra` gate, like the dashboard.
 */
#[Name(value: 'Spectra')]
#[Instructions(value: <<<'MARKDOWN'
    Spectra records every call this Laravel app makes to an AI provider (OpenAI, Anthropic, Google, ...): the model, the prompt and reply, tokens, cost, latency and errors. Use these tools to answer questions about the app's AI usage and to debug its AI features.

    - A request is one call to a provider. A trace groups the calls made for one piece of work (an HTTP request, a job, an agent run). A conversation groups the calls of one chat across turns. A trackable is the model a call is billed to, usually a user or a team.
    - Costs are in cents of the currency the answer names. A cost covers successful calls only: failed calls are counted, but cost nothing. A call whose model has no price is recorded at 0; `unpriced_requests` says how many. Mention both when you report a total.
    - Dates are whole days in the app's timezone, which every answer states. For "September" pass start_date YYYY-09-01 and end_date YYYY-09-30, with the year the user means (usually the latest September that has passed), and say which dates you used.
    - Prompts and replies hold what the app's users wrote. Quote only what the question needs.
    MARKDOWN)]
class SpectraServer extends Server
{
    /** @var array<int, class-string<Server\Tool>> */
    protected array $tools = [
        SearchRequestsTool::class,
        GetRequestTool::class,
        GetTraceTool::class,
        GetConversationTool::class,
        GetCostsTool::class,
        GetErrorsTool::class,
        GetOverviewTool::class,
        GetTrackableTool::class,
    ];

    /**
     * Create a new Spectra MCP server instance, reporting the installed Spectra version.
     */
    public function __construct(Transport $transport)
    {
        parent::__construct($transport);

        $this->version = ltrim(DashboardAssets::version(), 'v');
    }
}

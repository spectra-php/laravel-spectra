# MCP Server

You ask your coding agent why the support bot gave a customer a wrong answer yesterday. Without help, it can only read your code and guess. With Spectra's MCP server, it can open the conversation Spectra recorded, read the prompt your app sent and the reply that came back, and then look at the code that built that prompt.

<a name="what-is-mcp"></a>
## What Is MCP? {#what-is-mcp}

MCP, the [Model Context Protocol](https://modelcontextprotocol.io), is the way coding agents such as Claude Code and Cursor reach tools outside your editor. An **MCP server** offers a few **tools**, such as "find calls" or "get costs". The agent decides when to call one, and with what.

Spectra's MCP server gives the agent read-only access to what Spectra recorded: the AI calls your app made, with their prompts and replies, traces, conversations, costs and errors. The AI model is the agent's own. Spectra answers with the same database queries its dashboard runs, so it needs no AI model, embeddings or vector search.

With it, you can ask your agent things like:

- "How much did we spend on AI in September, by model?"
- "Why did costs go up yesterday?"
- "What's failing, and where in the code does it come from?"
- "Show me conversation `chat-81f2`. Why did the bot say the refund was sent?"

<a name="installation"></a>
## Installation

The server is built on [Laravel MCP](https://laravel.com/docs/mcp), which needs Laravel 12.41.1 or later. Install it in your app:

```shell
composer require laravel/mcp
```

The server is off until you turn it on, because what the agent reads goes to the agent's AI provider. Add this to your `.env`:

```ini
SPECTRA_MCP_ENABLED=true
```

Every tool needs the `viewSpectra` gate, the same gate as the dashboard. It allows only the `local` environment until you define it, so on your own machine there's nothing else to set up.

<a name="connecting-an-agent"></a>
## Connecting an Agent

The agent starts the server on your machine with an Artisan command, from your app's folder.

For **Claude Code**, run this in your app's folder:

```shell
claude mcp add spectra -- php artisan mcp:start spectra
```

For **Cursor**, add the server to `.cursor/mcp.json` in your app:

```json
{
    "mcpServers": {
        "spectra": {
            "command": "php",
            "args": ["artisan", "mcp:start", "spectra"]
        }
    }
}
```

Other agents take the same command: `php artisan mcp:start spectra`. To try the tools yourself, open them in the MCP Inspector:

```shell
php artisan mcp:inspector spectra
```

<a name="tools"></a>
## Tools

Every tool only reads. Each answers as the matching dashboard screen does, with the same numbers.

| Tool | What it answers |
| --- | --- |
| `search-requests` | Finds calls by period, provider, model, success or failure, trackable, tag, trace or conversation. Sorts by newest, cost, latency or tokens. Returns short rows without prompts or replies. |
| `get-request` | One call in full: the last user message and the reply as text, the stored request and response bodies, tokens, cost, latency, error, tags, metadata and its trace. |
| `get-trace` | One [trace](/usage#traces): its calls and spans in the order they ran, with the total cost, tokens and duration. |
| `get-conversation` | One [conversation](/usage#conversation-tracking): each turn's user message and reply, the models used, and the totals. |
| `get-costs` | What was spent in a period, optionally for one model, provider, trackable or tag, and broken down by model, provider, trackable, day or month. |
| `get-errors` | The failed calls of a period, grouped by what went wrong, as on the [Errors screen](/dashboard#errors). |
| `get-overview` | A period at a glance: calls, tokens, cost, average latency, the most used models, and the models without a price. |
| `get-trackable` | One user's (or other [trackable](/usage#user-attribution)'s) usage, latest calls and [budget](/budgets). |

<a name="periods"></a>
### Periods

Tools that read a period take either `period` (`today`, `week`, `month`, `year` or `all`, up to now) or a `start_date` and `end_date` (`YYYY-MM-DD`). Dates are whole days in your app's timezone. Every answer says which dates and timezone it used, so the agent can tell you.

<a name="costs"></a>
### Costs

When you ask "How much did we spend in September?", the agent calls `get-costs` with `start_date: 2026-09-01` and `end_date: 2026-09-30`. The answer looks like this:

```json
{
    "range": { "start": "2026-09-01", "end": "2026-09-30", "timezone": "Europe/Amsterdam" },
    "currency": "USD",
    "total": { "cents": 184213.5, "formatted": "$1,842.14" },
    "requests": 48210,
    "failed_requests": 312,
    "unpriced_requests": 140,
    "groups": []
}
```

As on the dashboard, the total covers successful calls only: failed calls are counted, but cost nothing. A call whose model has no price is recorded at $0, and `unpriced_requests` says how many there were, so the agent can tell you the total is missing them. See [Costs](/costs) and [Pricing](/pricing).

Add `group_by` to break the total down: `model`, `provider` or `trackable` (most expensive first), or `day` or `month` (in date order). "Spending per month this year" is one call with `period: year` and `group_by: month`.

<a name="long-text"></a>
### Long Text

`get-request`, `get-trace`, `get-conversation` and `get-errors` cut any text longer than 4,000 characters and say how much they left out. The agent can ask for more with `max_chars`, up to 50,000. Images, audio and video come back as dashboard links, not file contents.

<a name="privacy"></a>
## What the Agent Sees

The agent sees what Spectra stored, nothing more. If you don't store prompts or responses, or [redact](/configuration#redaction) them, the agent sees them as the dashboard does: missing or redacted. See [Storage](/configuration#storage).

Prompts and replies hold what your users wrote. Before you turn the server on outside your own machine, decide who should be able to read them, and set the `viewSpectra` gate to match.

<a name="over-http"></a>
## Over HTTP

Some agents can't run a command where your app runs, for example when the app is on a server. For them, Spectra can serve the same tools over HTTP. Turn it on as well:

```ini
SPECTRA_MCP_ENABLED=true
SPECTRA_MCP_WEB_ENABLED=true
```

The server then answers at `/mcp/spectra` (`SPECTRA_MCP_PATH`), behind the middleware in `spectra.mcp.web.middleware`: `api`, `auth:sanctum` and `throttle:60,1` by default. The agent sends a [Sanctum](https://laravel.com/docs/sanctum) API token of a user the `viewSpectra` gate allows:

```shell
claude mcp add --transport http spectra https://your-app.com/mcp/spectra --header "Authorization: Bearer YOUR_TOKEN"
```

Keep authentication in that middleware. Without it, anyone who finds the URL can read your stored prompts and replies. To use another guard, or OAuth through Passport, change the middleware; see [Authentication](https://laravel.com/docs/mcp#authentication) in the Laravel MCP docs.

<a name="configuration"></a>
## Configuration

```php
'mcp' => [
    'enabled' => env('SPECTRA_MCP_ENABLED', false),
    'web' => [
        'enabled' => env('SPECTRA_MCP_WEB_ENABLED', false),
        'path' => env('SPECTRA_MCP_PATH', 'mcp/spectra'),
        'middleware' => ['api', 'auth:sanctum', 'throttle:60,1'],
    ],
],
```

See [Configuration](/configuration#mcp).

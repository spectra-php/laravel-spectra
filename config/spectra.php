<?php

declare(strict_types=1);

use Spectra\Providers\Anthropic\Anthropic;
use Spectra\Providers\Cerebras\Cerebras;
use Spectra\Providers\Cohere\Cohere;
use Spectra\Providers\DeepInfra\DeepInfra;
use Spectra\Providers\ElevenLabs\ElevenLabs;
use Spectra\Providers\FalAi\FalAi;
use Spectra\Providers\Fireworks\Fireworks;
use Spectra\Providers\Google\Google;
use Spectra\Providers\Groq\Groq;
use Spectra\Providers\Mistral\Mistral;
use Spectra\Providers\Ollama\Ollama;
use Spectra\Providers\OpenAI\OpenAI;
use Spectra\Providers\OpenRouter\OpenRouter;
use Spectra\Providers\Perplexity\Perplexity;
use Spectra\Providers\Replicate\Replicate;
use Spectra\Providers\Scaleway\Scaleway;
use Spectra\Providers\Together\Together;
use Spectra\Providers\XAi\XAi;
use Spectra\Support\RequestTransformer;
use Spectra\Watchers\GuzzleWatcher;
use Spectra\Watchers\HttpWatcher;
use Spectra\Watchers\OpenAiWatcher;

return [

    /*
    |--------------------------------------------------------------------------
    | Spectra Master Switch
    |--------------------------------------------------------------------------
    |
    | This option may be used to disable AI observability entirely. When set
    | to false, no requests will be tracked and no data will be stored. This
    | is useful for local development or when you want to temporarily disable
    | observability without removing the package.
    |
    | Docs: https://spectraphp.com/configuration#master-switch
    |
    */

    'enabled' => env('SPECTRA_ENABLED', true),

    /*
    |--------------------------------------------------------------------------
    | Storage Configuration
    |--------------------------------------------------------------------------
    |
    | Configure how AI request data is stored. You can use a separate database
    | connection for Spectra data, control what content is stored, and set
    | limits on content length to manage storage size.
    |
    | Docs: https://spectraphp.com/configuration#storage
    |
    */

    'storage' => [

        /*
        |--------------------------------------------------------------------------
        | Database Connection
        |--------------------------------------------------------------------------
        |
        | The database connection to use for Spectra tables. Leave null to use
        | your application's default connection. You may want to use a separate
        | connection for high-volume applications to avoid impacting your main
        | database performance.
        |
        | Docs: https://spectraphp.com/configuration#storage
        |
        */

        'connection' => env('SPECTRA_DB_CONNECTION'),

        /*
        |--------------------------------------------------------------------------
        | Store Requests
        |--------------------------------------------------------------------------
        |
        | Whether to store AI request records in the database. When disabled,
        | requests will still be tracked in memory (for callbacks, events, etc.)
        | but will not be persisted to the database. Useful when you only want
        | real-time monitoring without historical data storage.
        |
        | Docs: https://spectraphp.com/configuration#storage
        |
        */

        'store_requests' => env('SPECTRA_STORE_REQUESTS', true),

        /*
        |--------------------------------------------------------------------------
        | Store Responses
        |--------------------------------------------------------------------------
        |
        | Whether to store the AI's response content. Disable this if you only
        | need usage metrics without storing the actual generated content.
        | Useful for privacy compliance or reducing storage costs.
        |
        | Docs: https://spectraphp.com/configuration#storage
        |
        */

        'store_responses' => env('SPECTRA_STORE_RESPONSES', true),

        /*
        |--------------------------------------------------------------------------
        | Store Prompts
        |--------------------------------------------------------------------------
        |
        | Whether to store the user's prompt text and chat messages. Disable this
        | if you have privacy concerns or want to reduce storage usage. When
        | disabled, you'll still see token counts and costs, but not the actual
        | content sent to the AI.
        |
        | Docs: https://spectraphp.com/configuration#storage
        |
        */

        'store_prompts' => env('SPECTRA_STORE_PROMPTS', true),

        /*
        |--------------------------------------------------------------------------
        | Store System Prompts
        |--------------------------------------------------------------------------
        |
        | Whether to keep system prompts in the stored request body. System
        | prompts often contain business logic or instructions you'd rather keep
        | private. When disabled, Spectra removes them before saving: system and
        | developer messages, and the system, instructions or systemInstruction
        | fields providers use, from the request and from a response that
        | echoes them (the OpenAI Responses API returns instructions).
        |
        | Docs: https://spectraphp.com/configuration#storage
        |
        */

        'store_system_prompts' => env('SPECTRA_STORE_SYSTEM_PROMPTS', true),

        /*
        |--------------------------------------------------------------------------
        | Store Tool Definitions
        |--------------------------------------------------------------------------
        |
        | Whether to keep function and tool definitions in the stored request
        | body. Tool schemas can be large and may describe internal APIs. When
        | disabled, Spectra removes the tools (and legacy functions) list before
        | saving, from the request and from a response that echoes it (the
        | OpenAI Responses API returns tools). Tool calls in responses are kept.
        |
        | Docs: https://spectraphp.com/configuration#storage
        |
        */

        'store_tools' => env('SPECTRA_STORE_TOOLS', true),

        /*
        |--------------------------------------------------------------------------
        | Store Request Data
        |--------------------------------------------------------------------------
        |
        | Whether to store the raw API request body (the full JSON sent to the
        | provider), which holds the prompts as well as sampling settings and
        | response formats. When unset, it follows store_prompts. Set it to true
        | to keep the body even with store_prompts off; prompts are then stored
        | with it. store_system_prompts and store_tools still apply.
        |
        | Docs: https://spectraphp.com/configuration#storage
        |
        */

        'store_request_data' => env('SPECTRA_STORE_REQUEST_DATA'),

        /*
        |--------------------------------------------------------------------------
        | Store Embeddings
        |--------------------------------------------------------------------------
        |
        | Whether to store embedding vector values in the response column.
        | Embedding requests are always tracked (tokens, costs, latency), but
        | the actual float-vector arrays can be very large. When disabled, the
        | vectors are replaced with [stripped] placeholders before storage.
        |
        | Docs: https://spectraphp.com/configuration#storage
        |
        */

        'store_embeddings' => env('SPECTRA_STORE_EMBEDDINGS', false),

        /*
        |--------------------------------------------------------------------------
        | Payload Sampling
        |--------------------------------------------------------------------------
        |
        | The share of traces (0 to 1) whose request and response bodies are
        | stored. Every call is still recorded with its tokens, cost, latency
        | and status; sampling only drops the bodies, which are most of the
        | storage. All calls of a trace are kept or dropped together, and
        | failed calls always keep theirs unless `keep_failures` is off.
        |
        | Docs: https://spectraphp.com/configuration#sampling
        |
        */

        'sampling' => [
            'rate' => (float) env('SPECTRA_PAYLOAD_SAMPLE_RATE', 1.0),
            'keep_failures' => true,
        ],

        /*
        |--------------------------------------------------------------------------
        | Redaction
        |--------------------------------------------------------------------------
        |
        | Masks personal data and secrets before anything is stored: request
        | and response bodies, error messages, span attributes and score
        | comments. A match becomes [REDACTED:email] and so on; token counts
        | and costs are unaffected. `patterns` picks the built-in ones (email,
        | credit_card, api_key, ip_address, phone); `custom` adds your own as
        | name => regex. Spectra::redactUsing() adds a callback.
        |
        | Docs: https://spectraphp.com/configuration#redaction
        |
        */

        'redaction' => [
            'enabled' => env('SPECTRA_REDACTION_ENABLED', false),
            'patterns' => ['email', 'credit_card', 'api_key', 'ip_address', 'phone'],
            'custom' => [
                // 'account' => '/ACC-\d{8}/',
            ],
        ],

        /*
        |--------------------------------------------------------------------------
        | Media Persistence
        |--------------------------------------------------------------------------
        |
        | Some AI endpoints return media with expiring URLs (e.g. DALL-E images
        | expire after ~1 hour, Sora videos have an expires_at timestamp). When
        | enabled, Spectra will download and persist generated media files to a
        | Laravel filesystem disk before the URLs expire.
        |
        | `disk` is the filesystem disk the files are stored on (null uses your
        | default disk) and `path` the folder on that disk.
        |
        | Docs: https://spectraphp.com/configuration#media-persistence
        |
        */

        'media' => [
            'enabled' => env('SPECTRA_MEDIA_ENABLED', false),
            'disk' => env('SPECTRA_MEDIA_DISK'),
            'path' => env('SPECTRA_MEDIA_PATH', 'spectra'),
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | API Keys
    |--------------------------------------------------------------------------
    |
    | Optional explicit API keys per provider. These take highest priority when
    | Spectra needs to make authenticated requests (e.g. downloading Sora videos).
    | If left null, Spectra auto-discovers keys from common config locations:
    | OpenAI SDK (openai.api_key), services.* config, and Prism providers.
    | Example; 'openai' => env('SPECTRA_OPENAI_API_KEY'),
    |
    | Docs: https://spectraphp.com/configuration#api-keys
    |
    */

    'api_keys' => [
        // ...
    ],

    /*
    |--------------------------------------------------------------------------
    | Provider Endpoint URLs
    |--------------------------------------------------------------------------
    |
    | Optional custom base URLs per provider. Use these when routing requests
    | through a proxy, gateway, or self-hosted endpoint instead of the
    | provider's default API URL. If left null, the provider's default
    | endpoint is used.
    |
    | When the laravel-ai package is installed, Spectra will also check
    | its config (ai.providers.{provider}.url) as a fallback.
    |
    | Example:
    |   'openai' => env('OPENAI_BASE_URL', 'https://api.openai.com'),
    |   'anthropic' => env('ANTHROPIC_BASE_URL', 'https://api.anthropic.com'),
    |
    | Docs: https://spectraphp.com/configuration#endpoint-urls
    |
    */

    'endpoint_urls' => [
        // ...
    ],

    /*
    |--------------------------------------------------------------------------
    | Queue Configuration
    |--------------------------------------------------------------------------
    |
    | Configure whether to persist AI request data via a queue job instead of
    | synchronously. This can improve response times for your application by
    | deferring database writes to a background worker.
    |
    | Docs: https://spectraphp.com/configuration#queue
    |
    */

    'queue' => [

        /*
        |--------------------------------------------------------------------------
        | Queue Enabled
        |--------------------------------------------------------------------------
        |
        | When enabled, AI request data will be dispatched to a queue job for
        | persistence instead of being saved synchronously. This requires a
        | running queue worker to process the jobs.
        |
        | Docs: https://spectraphp.com/configuration#queue
        |
        */

        'enabled' => env('SPECTRA_QUEUE_ENABLED', false),

        /*
        |--------------------------------------------------------------------------
        | Queue Connection
        |--------------------------------------------------------------------------
        |
        | The queue connection to use for persisting AI requests. Leave null to
        | use your application's default queue connection. You may want to use
        | a dedicated connection to separate AI observability work from your
        | application's main queue.
        |
        | Docs: https://spectraphp.com/configuration#queue
        |
        */

        'connection' => env('SPECTRA_QUEUE_CONNECTION'),

        /*
        |--------------------------------------------------------------------------
        | Queue Name
        |--------------------------------------------------------------------------
        |
        | The queue name to dispatch persistence jobs to. Use a separate queue
        | to prioritize or isolate AI observability work from other jobs.
        |
        | Docs: https://spectraphp.com/configuration#queue
        |
        */

        'queue' => env('SPECTRA_QUEUE_NAME'),

        /*
        |--------------------------------------------------------------------------
        | Delay
        |--------------------------------------------------------------------------
        |
        | The number of seconds to delay before processing the persistence job.
        | This can be useful to batch writes or reduce load during peak times.
        | Leave null for no delay.
        |
        | Docs: https://spectraphp.com/configuration#queue
        |
        */

        'delay' => env('SPECTRA_QUEUE_DELAY'),

        /*
        |--------------------------------------------------------------------------
        | After Response
        |--------------------------------------------------------------------------
        |
        | When enabled (and queue is disabled), AI request data will be persisted
        | after the HTTP response is sent to the client. This improves response
        | times without requiring a queue worker. Has no effect when queue is
        | enabled or when running in a non-HTTP context (e.g. console commands).
        |
        | Docs: https://spectraphp.com/configuration#persistence-modes
        |
        */

        'after_response' => env('SPECTRA_AFTER_RESPONSE', false),

    ],

    /*
    |--------------------------------------------------------------------------
    | Tracking Context
    |--------------------------------------------------------------------------
    |
    | Configure automatic context tracking for AI requests. Spectra can
    | automatically capture information about the request context to help
    | you understand how your AI features are being used.
    |
    | Docs: https://spectraphp.com/configuration#tracking-context
    |
    */

    'tracking' => [

        /*
        |--------------------------------------------------------------------------
        | Auto-Track User
        |--------------------------------------------------------------------------
        |
        | When enabled, Spectra will automatically associate AI requests with the
        | currently authenticated user. This allows you to see which users are
        | making requests and analyze per-user usage patterns.
        |
        | Docs: https://spectraphp.com/usage#user-attribution
        |
        */

        'auto_track_user' => true,

        /*
        |--------------------------------------------------------------------------
        | Capture IP Address
        |--------------------------------------------------------------------------
        |
        | Whether to capture the client's IP address. Useful for security audits
        | and geographic analysis. Disable this for privacy compliance (GDPR,
        | CCPA) or if you don't need location-based analytics.
        |
        | Docs: https://spectraphp.com/configuration#tracking-context
        |
        */

        'capture_ip' => true,

        /*
        |--------------------------------------------------------------------------
        | Capture User Agent
        |--------------------------------------------------------------------------
        |
        | Whether to capture the client's user agent string. Useful for
        | understanding which browsers/devices are using your AI features.
        | Disable this for privacy compliance if needed.
        |
        | Docs: https://spectraphp.com/configuration#tracking-context
        |
        */

        'capture_user_agent' => true,

        /*
        |--------------------------------------------------------------------------
        | Capture Request ID
        |--------------------------------------------------------------------------
        |
        | Whether to capture or generate a request ID for correlation with your
        | application logs. This helps link AI requests to specific HTTP requests
        | in your logging system. Uses X-Request-ID header if available.
        |
        | Docs: https://spectraphp.com/configuration#tracking-context
        |
        */

        'capture_request_id' => true,

        /*
        |--------------------------------------------------------------------------
        | Capture Origin
        |--------------------------------------------------------------------------
        |
        | Whether to store where each AI call came from: the queued job class,
        | the Artisan command, or the route pattern of the HTTP request (for
        | example "POST /chats/{chat}"). Only the pattern is stored, never the
        | URL, so ids and query strings stay out of the database. Traces use
        | it as their name in the dashboard.
        |
        | Docs: https://spectraphp.com/configuration#tracking-context
        |
        */

        'capture_origin' => env('SPECTRA_CAPTURE_ORIGIN', true),

        /*
        |--------------------------------------------------------------------------
        | Root Spans
        |--------------------------------------------------------------------------
        |
        | Whether each HTTP request, queued job and Artisan command that makes AI
        | calls gets a span of its own, named by its origin, with its calls and
        | Spectra::span() blocks nested inside. A queued job's span sits under
        | the span that dispatched it, so a trace reads request, job, call. Only
        | units of work that made at least one AI call are stored.
        |
        | Needs trace_per_request: with it off, each AI call is a trace of its
        | own, so there is no shared trace to hold a root span and none is
        | stored.
        |
        | Docs: https://spectraphp.com/usage#spans
        |
        */

        'root_spans' => env('SPECTRA_ROOT_SPANS', true),

        /*
        |--------------------------------------------------------------------------
        | Tool Spans
        |--------------------------------------------------------------------------
        |
        | Whether the tools a model asks for are drawn in the trace. When an AI
        | call sends tool results back to the model, Spectra records a "tool"
        | span per result, from the end of the previous call to the start of
        | this one, with the tool's arguments and result (stored only when
        | store_prompts is on, and subject to redaction and sampling). Tools
        | run through Spectra::tool() are recorded either way, timed exactly.
        |
        | Off by default: it adds spans to traces and OpenTelemetry exports.
        |
        | Docs: https://spectraphp.com/tools
        |
        */

        'tool_spans' => env('SPECTRA_TOOL_SPANS', false),

        /*
        |--------------------------------------------------------------------------
        | One Trace Per Request
        |--------------------------------------------------------------------------
        |
        | When enabled, every AI call made during the same HTTP request, queued
        | job, or Artisan command shares one trace id. Queued jobs dispatched
        | during a request keep the trace of that request. The dashboard then
        | shows all calls of a trace as one chain. When disabled, each AI call
        | gets its own trace id unless you set one with Spectra::withTraceId(),
        | and root_spans has no effect.
        |
        | Docs: https://spectraphp.com/usage#traces
        |
        */

        'trace_per_request' => env('SPECTRA_TRACE_PER_REQUEST', true),

        /*
        |--------------------------------------------------------------------------
        | Use Incoming Traceparent
        |--------------------------------------------------------------------------
        |
        | When the incoming HTTP request has a W3C "traceparent" header (sent by
        | an OpenTelemetry-aware proxy, gateway, or caller), Spectra uses its
        | trace id. Spectra's spans then join that distributed trace.
        |
        | Docs: https://spectraphp.com/opentelemetry#trace-correlation
        |
        */

        'use_traceparent' => env('SPECTRA_USE_TRACEPARENT', true),

        /*
        |--------------------------------------------------------------------------
        | Propagate Tags
        |--------------------------------------------------------------------------
        |
        | When enabled, a queued job inherits the tags of the request or job that
        | dispatched it: its global tags and the Spectra::withTags() tags around
        | the dispatch. The job's AI calls then carry them next to their own.
        |
        | Docs: https://spectraphp.com/tags#inherited-tags
        |
        */

        'propagate_tags' => env('SPECTRA_PROPAGATE_TAGS', true),

    ],

    /*
    |--------------------------------------------------------------------------
    | Dashboard Configuration
    |--------------------------------------------------------------------------
    |
    | Configure the Spectra dashboard. The dashboard provides a web interface
    | for viewing AI request history, usage statistics, and cost analytics.
    |
    | Docs: https://spectraphp.com/configuration#dashboard
    |
    */

    'dashboard' => [

        /*
        |--------------------------------------------------------------------------
        | Spectra Domain
        |--------------------------------------------------------------------------
        |
        | This is the subdomain where Spectra will be accessible from. If this
        | setting is null, Spectra will reside under the same domain as the
        | application. Otherwise, this value will serve as the subdomain.
        |
        | Example: 'spectra' would make the dashboard available at spectra.yourdomain.com
        |
        | Docs: https://spectraphp.com/configuration#dashboard
        |
        */

        'domain' => env('SPECTRA_DOMAIN'),

        /*
        |--------------------------------------------------------------------------
        | Dashboard Enabled
        |--------------------------------------------------------------------------
        |
        | Whether to enable the web dashboard. You may want to disable this in
        | production if you prefer to access data through the API or if you're
        | using a separate monitoring solution.
        |
        | Docs: https://spectraphp.com/configuration#dashboard
        |
        */

        'enabled' => env('SPECTRA_DASHBOARD_ENABLED', true),

        /*
        |--------------------------------------------------------------------------
        | Dashboard Path
        |--------------------------------------------------------------------------
        |
        | The URI path where the dashboard will be accessible. For example, if
        | set to 'spectra', the dashboard will be at https://yourdomain.com/spectra
        |
        | Docs: https://spectraphp.com/configuration#dashboard
        |
        */

        'path' => env('SPECTRA_PATH', 'spectra'),

        /*
        |--------------------------------------------------------------------------
        | Dashboard Middleware
        |--------------------------------------------------------------------------
        |
        | The middleware groups to apply to the dashboard routes. By default,
        | only the 'web' middleware is applied. Add 'auth' or custom middleware
        | to restrict access to authorized users.
        |
        | Example: ['web', 'auth', 'verified']
        |
        | Docs: https://spectraphp.com/configuration#dashboard
        |
        */

        'middleware' => ['web'],

        /*
        |--------------------------------------------------------------------------
        | Dashboard Maintenance
        |--------------------------------------------------------------------------
        |
        | Whether the dashboard's Maintenance screen may prune old data, rebuild
        | the daily stats and pause recording. Running them also needs the
        | `manageSpectra` gate, which allows only the local environment unless
        | you define it. Set this to false to keep these actions on the
        | command line only; the screen then shows the status read-only.
        |
        | Docs: https://spectraphp.com/dashboard#maintenance
        |
        */

        'maintenance' => env('SPECTRA_DASHBOARD_MAINTENANCE', true),

        /*
        |--------------------------------------------------------------------------
        | Dashboard Budgets
        |--------------------------------------------------------------------------
        |
        | Whether a trackable's budget may be set, changed and removed from its
        | page on the dashboard. Doing so also needs the `manageSpectra` gate,
        | which allows only the local environment unless you define it. Set
        | this to false to keep budgets in your code only; the page then shows
        | the budget read-only.
        |
        | Docs: https://spectraphp.com/budgets#dashboard
        |
        */

        'budgets' => env('SPECTRA_DASHBOARD_BUDGETS', true),

        /*
        |--------------------------------------------------------------------------
        | Dashboard Playground
        |--------------------------------------------------------------------------
        |
        | Whether the dashboard's Playground may send a new prompt, or a stored call
        | again with your edits, to try a different prompt or model. Each run is a
        | real call: it uses your API key, costs money, and sends the prompt to the
        | provider. So it is off by default, and running it also needs the
        | `manageSpectra` gate, which allows only the local environment unless you
        | define it. `timeout` is how long a run may wait for the provider, in
        | seconds.
        |
        | Docs: https://spectraphp.com/playground
        |
        */

        'playground' => [
            'enabled' => env('SPECTRA_PLAYGROUND_ENABLED', false),
            'timeout' => env('SPECTRA_PLAYGROUND_TIMEOUT', 120),
        ],

        /*
        |--------------------------------------------------------------------------
        | Dashboard Layout
        |--------------------------------------------------------------------------
        |
        | Controls which model types the dashboard displays stats for:
        |
        | - 'full': Show all model types with type distribution chart
        | - 'text': Show only text completion metrics
        | - 'embedding': Show only embedding metrics
        | - 'image': Show only image generation metrics
        | - 'video': Show only video generation metrics
        | - 'audio': Show both TTS and STT metrics
        |
        | Docs: https://spectraphp.com/configuration#dashboard
        |
        */

        'layout' => env('SPECTRA_DASHBOARD_LAYOUT', 'full'),

        /*
        |--------------------------------------------------------------------------
        | Read From Rollups
        |--------------------------------------------------------------------------
        |
        | Screens without a filter that needs individual calls read the daily
        | stats instead of scanning spectra_requests, so they stay fast on large
        | tables. Turn it off to read the requests themselves, for example while
        | the daily stats are out of step (see spectra:rebuild-stats).
        |
        | Docs: https://spectraphp.com/configuration#dashboard
        |
        */

        'read_from_rollups' => env('SPECTRA_DASHBOARD_READ_FROM_ROLLUPS', true),

        /*
        |--------------------------------------------------------------------------
        | Exact Row Limit
        |--------------------------------------------------------------------------
        |
        | How many calls a period may hold before the lists stop reading all of
        | them. Past it, traces and conversations list the latest ones and mark
        | their counts and totals as estimates, and the requests list sorts only
        | this many of the latest calls by cost, tokens or latency, and says so.
        |
        */

        'exact_row_limit' => (int) env('SPECTRA_DASHBOARD_EXACT_ROW_LIMIT', 50000),

        /*
        |--------------------------------------------------------------------------
        | Date Format
        |--------------------------------------------------------------------------
        |
        | The date format used to display timestamps in the dashboard. Uses PHP
        | date format syntax (e.g. Carbon). All date formatting is done server-side
        | so that formats are consistent and timezone-aware.
        |
        | Common formats:
        | - 'M j, Y g:i A'      → Jan 7, 2026 3:45 PM
        | - 'Y-m-d H:i:s'       → 2026-01-07 15:45:30
        | - 'd/m/Y H:i'         → 07/01/2026 15:45
        | - 'F j, Y g:i:s A'    → January 7, 2026 3:45:30 PM
        |
        | Docs: https://spectraphp.com/configuration#dashboard
        |
        */

        'date_format' => env('SPECTRA_DATE_FORMAT', 'M j, Y g:i:s A'),

    ],

    /*
    |--------------------------------------------------------------------------
    | Dashboards
    |--------------------------------------------------------------------------
    |
    | Read-only pages you design for someone outside Spectra's own dashboard,
    | such as a customer who wants to see their own usage. They give people who
    | can't open Spectra's dashboard access to data, so they are off by default,
    | and designing one needs the `manageSpectra` gate.
    |
    | `middleware` guards the pages instead of the dashboard's own middleware.
    | Viewers log in through your app, so keep `auth` here, naming your guard
    | if they use another one (`auth:customer`). `domain` serves the pages on
    | another domain; null answers on any.
    |
    | Docs: https://spectraphp.com/dashboards
    |
    */

    'dashboards' => [
        'enabled' => env('SPECTRA_DASHBOARDS_ENABLED', false),
        'middleware' => ['web', 'auth', 'throttle:60,1'],
        'domain' => env('SPECTRA_DASHBOARDS_DOMAIN'),
    ],

    /*
    |--------------------------------------------------------------------------
    | MCP Server
    |--------------------------------------------------------------------------
    |
    | Lets a coding agent (Claude Code, Cursor, ...) read the calls Spectra
    | stored: their prompts and replies, traces, conversations, costs and
    | errors. It needs the laravel/mcp package, and only reads. What the agent
    | reads goes to its own AI provider, so the server is off by default, and
    | every tool needs the `viewSpectra` gate, which allows only the local
    | environment unless you define it.
    |
    | With `enabled` on, the agent starts the server on your machine with
    | `php artisan mcp:start spectra`. `web` also serves it over HTTP at `path`,
    | for agents that can't run a command there; keep `auth` in its
    | `middleware`, because the server hands out stored prompts and replies.
    |
    | Docs: https://spectraphp.com/mcp
    |
    */

    'mcp' => [
        'enabled' => env('SPECTRA_MCP_ENABLED', false),
        'web' => [
            'enabled' => env('SPECTRA_MCP_WEB_ENABLED', false),
            'path' => env('SPECTRA_MCP_PATH', 'mcp/spectra'),
            'middleware' => ['api', 'auth:sanctum', 'throttle:60,1'],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Cost Configuration
    |--------------------------------------------------------------------------
    |
    | Configure cost tracking and custom pricing overrides. Spectra includes
    | built-in pricing for popular models, but you can override these values
    | if you have negotiated custom rates or need to track internal costs.
    |
    | Docs: https://spectraphp.com/configuration#costs
    |
    */

    'costs' => [

        /*
        |--------------------------------------------------------------------------
        | Cost Tracking Enabled
        |--------------------------------------------------------------------------
        |
        | Whether to calculate and store costs for AI requests. When enabled,
        | Spectra will calculate costs based on token usage and model pricing.
        |
        | Docs: https://spectraphp.com/configuration#costs
        |
        */

        'enabled' => true,

        /*
        |--------------------------------------------------------------------------
        | Currency
        |--------------------------------------------------------------------------
        |
        | The currency costs are reported and stored in (cents of this
        | currency). Catalog prices written in another currency (Scaleway
        | bills in EUR) and costs that providers report in USD are converted
        | with the exchange rates below.
        |
        | Docs: https://spectraphp.com/costs#currency-conversion
        |
        */

        'currency' => 'USD',

        /*
        |--------------------------------------------------------------------------
        | Exchange Rates
        |--------------------------------------------------------------------------
        |
        | How many units of the reporting currency one unit of another
        | currency is worth, e.g. ['EUR' => 1.17] when reporting in USD, or
        | ['USD' => 0.86] when reporting in EUR. A missing rate counts as 1:1
        | and Spectra logs a warning once per process. Update the rates now
        | and then; Spectra does not fetch them.
        |
        | Docs: https://spectraphp.com/costs#currency-conversion
        |
        */

        'exchange_rates' => [
            // 'EUR' => 1.17,
        ],

        /*
        |--------------------------------------------------------------------------
        | Currency Symbol
        |--------------------------------------------------------------------------
        |
        | The symbol to display before cost values in the dashboard. Common
        | symbols: '$' (USD), '€' (EUR), '£' (GBP), '¥' (JPY/CNY).
        |
        | Docs: https://spectraphp.com/configuration#costs
        |
        */

        'currency_symbol' => '$',

        /*
        |--------------------------------------------------------------------------
        | Provider Settings
        |--------------------------------------------------------------------------
        |
        | Per-provider configuration for cost calculation. Each provider can have
        | its own settings that affect pricing.
        |
        | `default_tier` is used when neither the request nor the response says
        | which tier served it, and you didn't set one with
        | Spectra::withPricingTier(). Tiers: 'standard' (default), 'batch',
        | 'flex', 'priority' (OpenAI "Fast"), 'fast' (Anthropic fast mode),
        | 'ultrafast', 'hd'. Any provider slug may be listed here.
        |
        | Docs: https://spectraphp.com/costs#configuring-tiers
        |
        */

        'provider_settings' => [
            'openai' => [
                'default_tier' => env('SPECTRA_OPENAI_PRICING_TIER', 'standard'),
            ],
            'anthropic' => [
                'default_tier' => env('SPECTRA_ANTHROPIC_PRICING_TIER', 'standard'),
            ],
        ],

        /*
        |--------------------------------------------------------------------------
        | Pricing File
        |--------------------------------------------------------------------------
        |
        | Prices come from the catalog bundled with Spectra
        | (resources/pricing/catalog.json in the package), generated from the
        | providers' pricing pages. To bill with prices of your own, point
        | `pricing_path` at a file in the same format: a model in it replaces
        | the bundled model with the same id, and every other model keeps its
        | bundled price. `php artisan spectra:pricing-sync` writes that file
        | for you. Commit it, so every environment bills the same prices. A
        | relative path is relative to the app's root.
        |
        | Docs: https://spectraphp.com/pricing#your-own-prices
        |
        */

        'pricing_path' => env('SPECTRA_PRICING_PATH'),

        /*
        |--------------------------------------------------------------------------
        | Pricing Cache
        |--------------------------------------------------------------------------
        |
        | The pricing files are read and indexed once per process. With the
        | cache on, the index is kept in your cache store instead and rebuilt
        | when a pricing file changes or the package is updated. `store` is a
        | store from config/cache.php (null: the default store); `ttl` is in
        | seconds (0: until a file changes).
        |
        | Docs: https://spectraphp.com/pricing#caching
        |
        */

        'cache' => [
            'enabled' => (bool) env('SPECTRA_PRICING_CACHE', true),
            'store' => env('SPECTRA_PRICING_CACHE_STORE'),
            'ttl' => (int) env('SPECTRA_PRICING_CACHE_TTL', 86400),
        ],

        /*
        |--------------------------------------------------------------------------
        | Price Feeds
        |--------------------------------------------------------------------------
        |
        | `spectra:pricing-sync` reads LiteLLM's cost map, a public JSON file,
        | and saves the prices that differ from the bundled catalog to your
        | pricing file. It needs no key, and only the command calls it;
        | tracking never does. A model the catalog doesn't have is added only
        | when models.dev lists it at the same price. Change a URL to read a
        | mirror, or a fixed commit of LiteLLM's file.
        |
        | Docs: https://spectraphp.com/pricing#syncing-prices
        |
        */

        'feeds' => [
            'litellm' => env('SPECTRA_PRICING_FEED_LITELLM', 'https://raw.githubusercontent.com/BerriAI/litellm/main/model_prices_and_context_window.json'),
            'models_dev' => env('SPECTRA_PRICING_FEED_MODELS_DEV', 'https://models.dev/api.json'),
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Budget Configuration
    |--------------------------------------------------------------------------
    |
    | Configure budget enforcement for AI requests. Budgets allow you to set
    | spending limits per user, team, or globally. You can enforce hard limits
    | that block requests or soft limits that only send warnings.
    |
    | Docs: https://spectraphp.com/budgets#configuration
    |
    */

    'budget' => [

        /*
        |--------------------------------------------------------------------------
        | Budget Enforcement Enabled
        |--------------------------------------------------------------------------
        |
        | Whether to enable budget checking and enforcement. When disabled,
        | budget limits will not be checked and all requests will be allowed.
        |
        | Docs: https://spectraphp.com/budgets#configuration
        |
        */

        'enabled' => env('SPECTRA_BUDGET_ENABLED', true),

        /*
        |--------------------------------------------------------------------------
        | Default Provider
        |--------------------------------------------------------------------------
        |
        | The provider the budget middleware checks when the route gives none
        | (`spectra.budget` without arguments). It matters only for budgets
        | with an allowed-providers list.
        |
        | Docs: https://spectraphp.com/budgets#middleware-enforcement
        |
        */

        'default_provider' => 'openai',

        /*
        |--------------------------------------------------------------------------
        | Default Model
        |--------------------------------------------------------------------------
        |
        | The model the budget middleware checks when the route gives none
        | (`spectra.budget:openai` or no arguments). It matters only for
        | budgets with an allowed-models list.
        |
        | Docs: https://spectraphp.com/budgets#middleware-enforcement
        |
        */

        'default_model' => 'gpt-5.2',

    ],

    /*
    |--------------------------------------------------------------------------
    | Alerts
    |--------------------------------------------------------------------------
    |
    | Rules `php artisan spectra:check-alerts` checks over the stored calls.
    | Schedule the command every few minutes. Each rule watches one metric
    | over a `window` of minutes (default 15): error_rate (0-1), latency_p95
    | or latency_avg (milliseconds, successful calls), cost (cents) or
    | requests (count), and fires when it goes `above` or `below` its
    | threshold. Rate and latency rules wait for `min_requests` calls in the
    | window (default 10).
    | `provider` and `model` narrow a rule to one provider or model.
    |
    | A firing rule notifies once, then again after `cooldown` minutes
    | while it keeps firing, and once more when it recovers. It
    | also dispatches the AlertTriggered and AlertResolved events.
    |
    | `notify` lists the channels: email addresses, a Slack incoming webhook
    | URL and a webhook URL. Leave a channel null to skip it.
    |
    */

    'alerts' => [

        'rules' => [
            // ['name' => 'High error rate', 'metric' => 'error_rate', 'above' => 0.1, 'window' => 15],
            // ['name' => 'Slow OpenAI', 'metric' => 'latency_p95', 'above' => 20000, 'provider' => 'openai'],
            // ['name' => 'Spend spike', 'metric' => 'cost', 'above' => 5000, 'window' => 60],
        ],

        'cooldown' => (int) env('SPECTRA_ALERTS_COOLDOWN', 60),

        'notify' => [
            // Comma-separated email addresses.
            'mail' => env('SPECTRA_ALERTS_MAIL'),
            'slack_webhook_url' => env('SPECTRA_ALERTS_SLACK_WEBHOOK_URL'),
            // Receives a JSON POST with the alert, its status, metric, value and threshold.
            'webhook_url' => env('SPECTRA_ALERTS_WEBHOOK_URL'),
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Annotation Queues
    |--------------------------------------------------------------------------
    |
    | Queues of traces for people to review on the dashboard's Review screen.
    | Each queue names the scores a reviewer gives: `boolean` (yes or no),
    | `numeric` with a `min` and `max`, or `categorical` with `options`. The
    | scores are saved like any other, with the Annotation source.
    |
    | `sample` queues that share of the traces whose calls match `filter`
    | (provider, model, prompt_name, prompt_version, tag, origin, failed) as
    | they are recorded. Without it, add traces with Spectra::queueForReview()
    | or from a trace's page. Reviewing needs the annotateSpectra gate, which
    | follows viewSpectra unless you define it.
    |
    | Docs: https://spectraphp.com/annotations
    |
    */

    'annotations' => [

        'queues' => [
            // 'support-review' => [
            //     'description' => 'Check the support agent\'s answers',
            //     'scores' => [
            //         'helpful' => 'boolean',
            //         'accuracy' => ['type' => 'numeric', 'min' => 1, 'max' => 5],
            //         'issue' => ['type' => 'categorical', 'options' => ['wrong-facts', 'tone', 'incomplete']],
            //     ],
            //     'sample' => 0.05,
            //     'filter' => ['prompt_name' => 'support-answer'],
            // ],
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Automatic HTTP Watcher
    |--------------------------------------------------------------------------
    |
    | Configure the automatic HTTP watcher that intercepts requests to AI
    | providers without requiring manual tracking calls. This watches all
    | outgoing HTTP requests and automatically tracks those going to known
    | AI providers.
    |
    | Docs: https://spectraphp.com/configuration#watcher
    |
    */

    'watcher' => [

        /*
        |--------------------------------------------------------------------------
        | Watcher Enabled
        |--------------------------------------------------------------------------
        |
        | Whether to enable automatic request interception. When enabled,
        | all requests to known AI providers will be automatically tracked
        | without requiring manual Spectra::track() calls.
        |
        | Docs: https://spectraphp.com/configuration#watcher
        |
        */

        'enabled' => env('SPECTRA_WATCHER_ENABLED', true),

        /*
        |--------------------------------------------------------------------------
        | Watchers
        |--------------------------------------------------------------------------
        |
        | The watcher classes to register. Each watcher intercepts AI requests
        | through a different mechanism:
        |
        | - HttpWatcher: Intercepts requests made via Laravel's Http facade
        | - OpenAiWatcher: Intercepts requests made via the openai-php/laravel SDK
        | - GuzzleWatcher: Provides tracked Guzzle handler stacks for direct Guzzle usage
        |
        | Remove a watcher from this list to disable it.
        |
        | Docs: https://spectraphp.com/configuration#watcher
        |
        */

        'watchers' => [
            HttpWatcher::class,
            OpenAiWatcher::class,
            GuzzleWatcher::class,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Providers
    |--------------------------------------------------------------------------
    |
    | Map provider names to their provider classes. Providers handle extracting
    | usage data from provider-specific response formats. Each provider defines
    | a schema for extracting tokens, content, and metadata from API responses.
    |
    | You can add custom providers for providers not included by default, or
    | override existing providers with your own implementations.
    |
    | To create a custom provider, extend Spectra\Providers\Provider
    | and implement the handlers() method returning Handler instances that
    | know how to extract data from your provider's response format.
    |
    | Built-in providers you leave out stay active, so new providers reach
    | you without republishing this file. Set an entry to false to stop
    | tracking a built-in provider, e.g. 'ollama' => false.
    |
    | Docs: https://spectraphp.com/configuration#providers
    |
    */

    'providers' => [
        'openai' => ['class' => OpenAI::class, 'name' => 'OpenAI'],
        'anthropic' => ['class' => Anthropic::class, 'name' => 'Anthropic'],
        'google' => ['class' => Google::class, 'name' => 'Google AI'],
        'ollama' => ['class' => Ollama::class, 'name' => 'Ollama'],
        'openrouter' => ['class' => OpenRouter::class, 'name' => 'OpenRouter'],
        'cohere' => ['class' => Cohere::class, 'name' => 'Cohere'],
        'groq' => ['class' => Groq::class, 'name' => 'Groq'],
        'xai' => ['class' => XAi::class, 'name' => 'xAI'],
        'elevenlabs' => ['class' => ElevenLabs::class, 'name' => 'ElevenLabs'],
        'replicate' => ['class' => Replicate::class, 'name' => 'Replicate'],
        'mistral' => ['class' => Mistral::class, 'name' => 'Mistral'],
        'falai' => ['class' => FalAi::class, 'name' => 'fal.ai'],
        'scaleway' => ['class' => Scaleway::class, 'name' => 'Scaleway'],
        'together' => ['class' => Together::class, 'name' => 'Together AI'],
        'fireworks' => ['class' => Fireworks::class, 'name' => 'Fireworks AI'],
        'deepinfra' => ['class' => DeepInfra::class, 'name' => 'DeepInfra'],
        'cerebras' => ['class' => Cerebras::class, 'name' => 'Cerebras'],
        'perplexity' => ['class' => Perplexity::class, 'name' => 'Perplexity'],
    ],

    /*
    |--------------------------------------------------------------------------
    | External Integrations
    |--------------------------------------------------------------------------
    |
    | Configure integrations with external observability and debugging tools.
    | Spectra can export traces to OpenTelemetry-compatible backends for
    | enterprise observability.
    |
    | Docs: https://spectraphp.com/configuration#integrations
    |
    */

    'integrations' => [

        /*
        |--------------------------------------------------------------------------
        | Request Transformer
        |--------------------------------------------------------------------------
        |
        | Controls how SpectraRequest models are transformed into clean data
        | arrays for integrations and events. Extend RequestTransformer to add
        | or remove fields from the data that integrations receive.
        |
        | Override with your own class to add or remove fields.
        |
        | Docs: https://spectraphp.com/opentelemetry#request-transformer
        |
        */

        'request_transformer' => RequestTransformer::class,

        /*
        |--------------------------------------------------------------------------
        | OpenTelemetry Integration
        |--------------------------------------------------------------------------
        |
        | Export AI operation traces in OpenTelemetry format to any OTLP-compatible
        | backend. This enables integration with enterprise observability stacks:
        |
        | - Jaeger, Zipkin (open source)
        | - AWS X-Ray, Google Cloud Trace, Azure Monitor
        | - Datadog APM, New Relic, Splunk, Dynatrace
        | - Grafana Tempo, Honeycomb, Lightstep
        |
        | Docs: https://spectraphp.com/opentelemetry#configuration-options
        |
        */

        'opentelemetry' => [

            /*
            | Enable/disable OpenTelemetry export. When disabled, no traces
            | will be exported even if an endpoint is configured.
            |
            | Docs: https://spectraphp.com/opentelemetry#configuration-options
            */
            'enabled' => env('SPECTRA_OTEL_ENABLED', false),

            /*
            | The OTLP HTTP endpoint for trace export. Most collectors accept
            | traces at /v1/traces. Common endpoints:
            |
            | - Local collector: http://localhost:4318/v1/traces
            | - Jaeger: http://localhost:4318/v1/traces
            | - Grafana Tempo: http://tempo:4318/v1/traces
            |
            | For cloud providers, use their specific ingest endpoints.
            |
            | Docs: https://spectraphp.com/opentelemetry#configuration-options
            */
            'endpoint' => env('SPECTRA_OTEL_ENDPOINT', 'http://localhost:4318/v1/traces'),

            /*
            | Custom headers to include with OTLP requests. Useful for
            | authentication with cloud providers. Example:
            |
            | 'headers' => [
            |     'Authorization' => 'Bearer ' . env('OTEL_AUTH_TOKEN'),
            |     'x-api-key' => env('OTEL_API_KEY'),
            | ],
            |
            | Docs: https://spectraphp.com/opentelemetry#authentication
            */
            'headers' => [],

            /*
            | Service version to include in trace metadata. Helps identify
            | which version of your application generated the trace.
            |
            | Docs: https://spectraphp.com/opentelemetry#configuration-options
            */
            'service_version' => env('SPECTRA_OTEL_SERVICE_VERSION', '1.0.0'),

            /*
            | Additional resource attributes to include in all traces.
            | Useful for adding deployment-specific metadata.
            |
            | 'resource_attributes' => [
            |     'deployment.region' => 'us-east-1',
            |     'k8s.namespace' => 'production',
            | ],
            |
            | Docs: https://spectraphp.com/opentelemetry#resource-attributes
            */
            'resource_attributes' => [],

            /*
            | Timeout in seconds for OTLP HTTP requests.
            |
            | Docs: https://spectraphp.com/opentelemetry#configuration-options
            */
            'timeout' => (int) env('SPECTRA_OTEL_TIMEOUT', 10),

            /*
            | Custom span builder class. Implement Spectra\Contracts\SpanBuilder
            | to control how OpenTelemetry spans are built from request data.
            |
            | The default builder follows OpenTelemetry GenAI semantic conventions.
            | Extend DefaultSpanBuilder to customize span names, attributes, or
            | status, or implement SpanBuilder from scratch for full control.
            |
            | Set to null to use the default span builder.
            |
            | Docs: https://spectraphp.com/opentelemetry#customizing-spans
            */
            'span_builder' => null,

        ],

    ],

];

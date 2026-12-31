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

/*
 * Every setting is explained in full at https://spectraphp.com/configuration.
 */
return [

    /*
    |--------------------------------------------------------------------------
    | Master Switch
    |--------------------------------------------------------------------------
    |
    | Set to false to stop tracking: no AI call is recorded and nothing is
    | stored.
    |
    | Docs: https://spectraphp.com/configuration#master-switch
    |
    */

    'enabled' => env('SPECTRA_ENABLED', default: true),

    /*
    |--------------------------------------------------------------------------
    | Storage
    |--------------------------------------------------------------------------
    |
    | Where the calls are stored and how much of each one is kept. Tokens,
    | cost, latency and status are always recorded; the `store_*` switches
    | decide which parts of the request and response bodies are saved.
    |
    | Docs: https://spectraphp.com/configuration#storage
    |
    */

    'storage' => [

        // The database connection of Spectra's tables. Null is your default connection.
        'connection' => env('SPECTRA_DB_CONNECTION'),

        // False tracks calls for events and callbacks without saving them.
        'store_requests' => env('SPECTRA_STORE_REQUESTS', default: true),

        // The reply the model gave.
        'store_responses' => env('SPECTRA_STORE_RESPONSES', default: true),

        // The prompt text and chat messages.
        'store_prompts' => env('SPECTRA_STORE_PROMPTS', default: true),

        // System and developer messages, and the `system` or `instructions` field.
        'store_system_prompts' => env('SPECTRA_STORE_SYSTEM_PROMPTS', default: true),

        // Tool and function definitions. Tool calls in responses are always kept.
        'store_tools' => env('SPECTRA_STORE_TOOLS', default: true),

        // The raw request body. Null follows `store_prompts`; true keeps it
        // (prompts included) even with `store_prompts` off.
        'store_request_data' => env('SPECTRA_STORE_REQUEST_DATA'),

        // Embedding vectors. Off, they are replaced with a placeholder.
        'store_embeddings' => env('SPECTRA_STORE_EMBEDDINGS', default: false),

        /*
        | The share of traces (0 to 1) whose bodies are stored. Every call is
        | still recorded; failed calls keep their bodies unless
        | `keep_failures` is off.
        |
        | Docs: https://spectraphp.com/configuration#sampling
        */

        'sampling' => [
            'rate' => (float) env('SPECTRA_PAYLOAD_SAMPLE_RATE', 1.0),
            'keep_failures' => true,
        ],

        /*
        | Masks personal data and secrets before anything is stored. `patterns`
        | picks the built-in ones; `custom` adds your own as name => regex.
        |
        | Docs: https://spectraphp.com/configuration#redaction
        */

        'redaction' => [
            'enabled' => env('SPECTRA_REDACTION_ENABLED', default: false),
            'patterns' => ['email', 'credit_card', 'api_key', 'ip_address', 'phone'],
            'custom' => [
                // 'account' => '/ACC-\d{8}/',
            ],
        ],

        /*
        | Downloads generated images, audio and video to a filesystem disk
        | before the provider's URLs expire. Null `disk` is your default disk.
        |
        | Docs: https://spectraphp.com/configuration#media-persistence
        */

        'media' => [
            'enabled' => env('SPECTRA_MEDIA_ENABLED', default: false),
            'disk' => env('SPECTRA_MEDIA_DISK'),
            'path' => env('SPECTRA_MEDIA_PATH', 'spectra'),
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | API Keys and Endpoint URLs
    |--------------------------------------------------------------------------
    |
    | Per provider, for the requests Spectra makes itself (downloading a
    | video, the Playground). Left empty, the key and URL are found in your
    | app's own config: openai.*, services.*, Prism and laravel/ai.
    |
    | Example: 'openai' => env('SPECTRA_OPENAI_API_KEY')
    |
    | Docs: https://spectraphp.com/configuration#api-keys
    |
    */

    'api_keys' => [
        // ...
    ],

    'endpoint_urls' => [
        // ...
    ],

    /*
    |--------------------------------------------------------------------------
    | Queue
    |--------------------------------------------------------------------------
    |
    | Calls are saved in the request that made them. `enabled` saves them in
    | a queued job instead (it needs a worker); `after_response` saves them
    | after the response is sent, without a queue. Null `connection` and
    | `queue` are your defaults; `delay` is in seconds.
    |
    | Docs: https://spectraphp.com/configuration#queue
    |
    */

    'queue' => [
        'enabled' => env('SPECTRA_QUEUE_ENABLED', default: false),
        'connection' => env('SPECTRA_QUEUE_CONNECTION'),
        'queue' => env('SPECTRA_QUEUE_NAME'),
        'delay' => env('SPECTRA_QUEUE_DELAY'),
        'after_response' => env('SPECTRA_AFTER_RESPONSE', default: false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Tracking Context
    |--------------------------------------------------------------------------
    |
    | What Spectra records about where a call came from, and how calls are
    | grouped into traces.
    |
    | Docs: https://spectraphp.com/configuration#tracking-context
    |
    */

    'tracking' => [

        // Attach each call to the authenticated user.
        'auto_track_user' => true,

        // Turn these off for privacy rules such as GDPR.
        'capture_ip' => true,
        'capture_user_agent' => true,

        // The X-Request-ID header, or a generated id, to match calls with your logs.
        'capture_request_id' => true,

        // The job class, Artisan command or route pattern (never the URL) a call came from.
        'capture_origin' => env('SPECTRA_CAPTURE_ORIGIN', default: true),

        // Every call of one HTTP request, queued job or command shares a trace.
        'trace_per_request' => env('SPECTRA_TRACE_PER_REQUEST', default: true),

        // A span per request, job and command, with its calls inside. Needs `trace_per_request`.
        'root_spans' => env('SPECTRA_ROOT_SPANS', default: true),

        // A span per tool result sent back to the model. Adds spans to traces and exports.
        'tool_spans' => env('SPECTRA_TOOL_SPANS', default: false),

        // Join the trace of an incoming W3C `traceparent` header.
        'use_traceparent' => env('SPECTRA_USE_TRACEPARENT', default: true),

        // A queued job inherits the tags of the request or job that dispatched it.
        'propagate_tags' => env('SPECTRA_PROPAGATE_TAGS', default: true),

    ],

    /*
    |--------------------------------------------------------------------------
    | Dashboard
    |--------------------------------------------------------------------------
    |
    | The web dashboard, at `path` (and on `domain`, when set). It opens only
    | in the local environment until you define the `viewSpectra` gate; the
    | actions that change something also need the `manageSpectra` gate.
    |
    | Docs: https://spectraphp.com/configuration#dashboard
    |
    */

    'dashboard' => [

        'enabled' => env('SPECTRA_DASHBOARD_ENABLED', default: true),
        'domain' => env('SPECTRA_DOMAIN'),
        'path' => env('SPECTRA_PATH', 'spectra'),
        'middleware' => ['web'],

        // Pruning, rebuilding stats and pausing from the Maintenance screen.
        'maintenance' => env('SPECTRA_DASHBOARD_MAINTENANCE', default: true),

        // Setting and removing a trackable's budget from its page.
        'budgets' => env('SPECTRA_DASHBOARD_BUDGETS', default: true),

        // Sending a prompt, or a stored call again with edits. Every run is a
        // real, paid call to the provider. `timeout` is in seconds.
        'playground' => [
            'enabled' => env('SPECTRA_PLAYGROUND_ENABLED', default: false),
            'timeout' => env('SPECTRA_PLAYGROUND_TIMEOUT', 120),
        ],

        // The model types shown: full, text, embedding, image, video or audio.
        'layout' => env('SPECTRA_DASHBOARD_LAYOUT', 'full'),

        // Read the daily stats instead of scanning every call, where a screen allows it.
        'read_from_rollups' => env('SPECTRA_DASHBOARD_READ_FROM_ROLLUPS', default: true),

        // Past this many calls in a period, lists show the latest ones and mark totals as estimates.
        'exact_row_limit' => (int) env('SPECTRA_DASHBOARD_EXACT_ROW_LIMIT', 50000),

        // PHP date format, e.g. 'Y-m-d H:i:s'.
        'date_format' => env('SPECTRA_DATE_FORMAT', 'M j, Y g:i:s A'),

    ],

    /*
    |--------------------------------------------------------------------------
    | Dashboards
    |--------------------------------------------------------------------------
    |
    | Read-only pages you design for people outside Spectra's own dashboard,
    | such as a customer who wants to see their own usage. Viewers log in
    | through your app, so keep `auth` in `middleware`.
    |
    | Docs: https://spectraphp.com/dashboards
    |
    */

    'dashboards' => [
        'enabled' => env('SPECTRA_DASHBOARDS_ENABLED', default: false),
        'middleware' => ['web', 'auth', 'throttle:60,1'],
        'domain' => env('SPECTRA_DASHBOARDS_DOMAIN'),
    ],

    /*
    |--------------------------------------------------------------------------
    | MCP Server
    |--------------------------------------------------------------------------
    |
    | Lets a coding agent read the stored calls. It needs laravel/mcp, only
    | reads, and every tool needs the `viewSpectra` gate. `web` also serves
    | it over HTTP; keep `auth` in its `middleware`.
    |
    | Docs: https://spectraphp.com/mcp
    |
    */

    'mcp' => [
        'enabled' => env('SPECTRA_MCP_ENABLED', default: false),
        'web' => [
            'enabled' => env('SPECTRA_MCP_WEB_ENABLED', default: false),
            'path' => env('SPECTRA_MCP_PATH', 'mcp/spectra'),
            'middleware' => ['api', 'auth:sanctum', 'throttle:60,1'],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Costs
    |--------------------------------------------------------------------------
    |
    | Costs are stored in cents of `currency`. Prices in another currency are
    | converted with `exchange_rates`, which Spectra does not fetch: a
    | missing rate counts as 1:1.
    |
    | Docs: https://spectraphp.com/configuration#costs
    |
    */

    'costs' => [

        'enabled' => true,
        'currency' => 'USD',
        'currency_symbol' => '$',

        // Units of `currency` that one unit of another currency is worth.
        'exchange_rates' => [
            // 'EUR' => 1.17,
        ],

        // The pricing tier used when neither you, the request nor the response
        // names one: standard, batch, flex, priority, fast, ultrafast or hd.
        'provider_settings' => [
            'openai' => [
                'default_tier' => env('SPECTRA_OPENAI_PRICING_TIER', 'standard'),
            ],
            'anthropic' => [
                'default_tier' => env('SPECTRA_ANTHROPIC_PRICING_TIER', 'standard'),
            ],
        ],

        /*
        | Prices are read from `url`, by default the reviewed catalog in
        | Spectra's repository, so you bill with a new price without updating
        | the package. If the URL can't be reached, Spectra bills with the
        | last copy, or with the catalog bundled with the package. Leave
        | `url` empty to use only the bundled one.
        |
        | Docs: https://spectraphp.com/pricing#latest-prices
        */

        'catalog' => [

            'url' => env('SPECTRA_PRICING_URL', 'https://raw.githubusercontent.com/spectra-php/laravel-spectra/main/resources/pricing/catalog.json'),

            // Seconds a copy is used before a newer one is downloaded, after a
            // response is sent. 0 asks the URL on every request, which then waits.
            'ttl' => (int) env('SPECTRA_PRICING_URL_TTL', 86400),

            // Seconds to wait for the URL.
            'timeout' => (int) env('SPECTRA_PRICING_URL_TIMEOUT', 5),

            // The cache store that keeps the copy. Null is your default store.
            // It has to outlive a request, so not `array`.
            'store' => env('SPECTRA_PRICING_CACHE_STORE'),

            // Keep the index built from the prices in the store too, instead
            // of building it in every process.
            'index_cache' => (bool) env('SPECTRA_PRICING_CACHE', default: true),

            // A pricing file of your own. Its models replace the catalog's
            // models with the same id. A relative path starts at the app's root.
            'path' => env('SPECTRA_PRICING_PATH'),

        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Budgets
    |--------------------------------------------------------------------------
    |
    | Spending limits per user, team or other model. The defaults are what
    | the `spectra.budget` middleware checks when the route names no
    | provider or model.
    |
    | Docs: https://spectraphp.com/budgets#configuration
    |
    */

    'budget' => [
        'enabled' => env('SPECTRA_BUDGET_ENABLED', default: true),
        'default_provider' => 'openai',
        'default_model' => 'gpt-5.2',
    ],

    /*
    |--------------------------------------------------------------------------
    | Alerts
    |--------------------------------------------------------------------------
    |
    | Rules that `php artisan spectra:check-alerts` checks over the stored
    | calls; schedule it every few minutes. A firing rule notifies once,
    | again after `cooldown` minutes, and once more when it recovers.
    |
    | Docs: https://spectraphp.com/alerts
    |
    */

    'alerts' => [

        'rules' => [
            // ['name' => 'High error rate', 'metric' => 'error_rate', 'above' => 0.1, 'window' => 15],
            // ['name' => 'Slow OpenAI', 'metric' => 'latency_p95', 'above' => 20000, 'provider' => 'openai'],
            // ['name' => 'Spend spike', 'metric' => 'cost', 'above' => 5000, 'window' => 60],
        ],

        'cooldown' => (int) env('SPECTRA_ALERTS_COOLDOWN', 60),

        // Leave a channel null to skip it. `mail` takes comma-separated addresses.
        'notify' => [
            'mail' => env('SPECTRA_ALERTS_MAIL'),
            'slack_webhook_url' => env('SPECTRA_ALERTS_SLACK_WEBHOOK_URL'),
            'webhook_url' => env('SPECTRA_ALERTS_WEBHOOK_URL'),
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Annotation Queues
    |--------------------------------------------------------------------------
    |
    | Queues of traces for people to review on the dashboard. Each queue
    | names the scores a reviewer gives; `sample` adds that share of the
    | traces matching `filter` as they are recorded.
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
    | Judges
    |--------------------------------------------------------------------------
    |
    | Models that grade the answers your app gives, and save each grade as a
    | score. A judge sends the user's message and the reply to its provider,
    | and you pay for it. `sample` is the share of traces it grades, 0 for
    | only `php artisan spectra:judge`; `daily_limit` is in cents.
    |
    | Docs: https://spectraphp.com/judges
    |
    */

    'judges' => [
        // 'support-quality' => [
        //     'provider' => 'openai',
        //     'model' => 'gpt-5.4-mini',
        //     'question' => 'Does the reply answer the question politely?',
        //     'score' => ['name' => 'helpful', 'type' => 'boolean'],
        //     'sample' => 0.05,
        //     'filter' => ['prompt_name' => 'support-answer'],
        //     'daily_limit' => 100,
        // ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Watchers
    |--------------------------------------------------------------------------
    |
    | Watchers track requests to AI providers without any code of yours:
    | Laravel's Http facade, the openai-php/laravel SDK and Guzzle clients.
    | Remove one from the list to turn it off.
    |
    | Docs: https://spectraphp.com/configuration#watcher
    |
    */

    'watcher' => [
        'enabled' => env('SPECTRA_WATCHER_ENABLED', default: true),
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
    | The class that reads each provider's responses. Add your own by
    | extending Spectra\Providers\Provider. Built-in providers you leave out
    | stay active; set one to false to stop tracking it.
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
    | Integrations
    |--------------------------------------------------------------------------
    |
    | `opentelemetry` exports each call as a span to any OTLP backend (Jaeger,
    | Grafana Tempo, Datadog, Honeycomb and others). `request_transformer`
    | is the class that shapes a stored call for exports and events.
    |
    | Docs: https://spectraphp.com/opentelemetry#configuration-options
    |
    */

    'integrations' => [

        'request_transformer' => RequestTransformer::class,

        'opentelemetry' => [

            'enabled' => env('SPECTRA_OTEL_ENABLED', default: false),

            // The OTLP HTTP endpoint; most collectors take traces at /v1/traces.
            'endpoint' => env('SPECTRA_OTEL_ENDPOINT', 'http://localhost:4318/v1/traces'),

            // Sent with every export, e.g. ['Authorization' => 'Bearer '.env('OTEL_AUTH_TOKEN')].
            'headers' => [],

            // Your app's version, as it appears on the traces.
            'service_version' => env('SPECTRA_OTEL_SERVICE_VERSION', '1.0.0'),

            // Added to every trace, e.g. ['deployment.region' => 'us-east-1'].
            'resource_attributes' => [],

            // Seconds to wait for the endpoint.
            'timeout' => (int) env('SPECTRA_OTEL_TIMEOUT', 10),

            // A Spectra\Contracts\SpanBuilder class of your own. Null uses the default.
            'span_builder' => null,

        ],

    ],

];

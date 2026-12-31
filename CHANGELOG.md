# Changelog

All notable changes to `laravel-spectra` will be documented in this file.

## v5.0.0 - Unreleased

Spectra 5.0 reads its prices from GitHub once a day, so you bill with a new price without updating the package, and can have a model grade your live answers. It needs Laravel 13.5 and PHP 8.3, and its config file is a third of the length it was. See the [upgrade guide](https://spectraphp.com/upgrade#from-4x-to-5).

#### Added

- Judges: a model can grade a share of your live answers. Add one under `judges` in `config/spectra.php` with a question, a score, a filter and a daily limit in cents, and each grade is saved as a score on the call with the model's reason. It runs on your queue, and its calls have a trace of their own and count towards no one's budget. No judge is on until you add one. See [Judges](https://spectraphp.com/judges)
- `spectra:judge` has a judge grade recent answers, to try its question first (`--preview`) or to grade answers from before you added it
- Dashboard: the Evals screen lists your judges with what each spent today, and why one isn't grading
- Alerts: the `score` metric watches the average of a score, so you hear when answers get worse. The webhook has a `score` field with its name
- Pricing: the latest reviewed catalog is read from `costs.catalog.url` (`SPECTRA_PRICING_URL`), by default the one in Spectra's repository, and kept in your cache for 24 hours (in a store that outlives a request: nothing is downloaded with the `array` or `null` store). It is downloaded after a response is sent, so no web request waits for it. Set `SPECTRA_PRICING_URL_TTL=0` to ask the URL each time the prices are loaded, or `SPECTRA_PRICING_URL=` to turn the download off. When GitHub is down, Spectra bills with the last copy, or with the catalog bundled with the package
- Testing: every Spectra model has a factory, such as `SpectraScore::factory()` and `SpectraBudget::factory()`. Only `SpectraRequest` had one
- `spectra:pricing-fetch` downloads the latest prices now
- Dashboard: the Prices card on the Maintenance screen shows how current the prices are, when they were last checked, and why the last download failed

#### Changed

- Requirements: PHP 8.3 or newer and Laravel 13.5 or newer. Laravel 12 and PHP 8.2 are no longer supported
- Code: commands, models, jobs and controllers use Laravel 13's attributes (`#[Signature]`, `#[Guarded]`, `#[Hidden]`, `#[Scope]`, `#[UniqueFor]`, `#[Authorize]`) in place of the properties and methods they had. Nothing changes in how you call them: `SpectraRequest::query()->successful()` works as before. It matters only if you extend one of these classes
- Code: controllers no longer extend `Illuminate\Routing\Controller`, as in a Laravel 13 app. `MediaUnavailableException` is an `HttpException`, so Laravel answers with its status and the media controllers catch nothing. `ScoreRecorded` uses `SerializesModels`, like the budget events: a queued listener gets the score loaded again from its id
- Dashboard API: a trackable endpoint called without `type` answers 422 with a validation error. It answered 400
- Models: the accessors of `SpectraTag`, `SpectraDailyStat` and `SpectraBudget` are `Attribute` methods (`slug()` in place of `getSlugAttribute()`), as `SpectraRequest`'s already were. Reading `$tag->slug` or setting `$budget->daily_limit` works as before
- Models: the `id` of a Spectra model is guarded, so `SpectraRequest::create(['id' => ...])` no longer sets it. Every other column is mass-assignable as before. Use `forceFill()` to set an id yourself
- Code: the package passes PHPStan at level 10, the strictest, with no ignored errors (it was level 8)
- Code: every Rector rule set for a Laravel package is on, with no rule skipped. Closures declare their return types, and boolean and null arguments are passed by name
- Models: `provider()` and `model()` on `SpectraRequest` and `SpectraDailyStat` are methods of their query builder (`ProviderModelBuilder`) in place of `scopeProvider()` and `scopeModel()`. Calling them works as before
- Integrations: a `request_transformer` or `span_builder` class of the wrong type throws an `InvalidArgumentException` that names the setting. It was a `TypeError`
- Tracking: a field of the wrong type in a provider's response (a list where text belongs) is read as missing. Before, it was reported to your exception handler as a `TypeError`. The request is recorded with its cost either way
- Config: `config/spectra.php` went from about 1,400 lines to under 600. Every setting has a short comment, and the full explanation is in the [configuration reference](https://spectraphp.com/configuration). Only the pricing keys moved; every other key and every env variable is the same
- Config: the pricing settings are one block, `costs.catalog`: `url`, `ttl`, `timeout`, `store`, `index_cache` and `path`. `costs.pricing_path` is `costs.catalog.path`, `costs.cache.store` is `costs.catalog.store`, and `costs.cache.enabled` is `costs.catalog.index_cache`. The env variables keep their names (`SPECTRA_PRICING_PATH`, `SPECTRA_PRICING_CACHE_STORE`, `SPECTRA_PRICING_CACHE`)
- Pricing: a queue worker loads the prices again every hour, so it no longer keeps the ones it started with until a restart
- Pricing: a model in the downloaded catalog that your version of Spectra can't read is billed at the price bundled with your version
- Releases: a price change no longer gets a patch release of its own. Merging it publishes it, and the next release carries it as its bundled catalog

#### Fixed

- Pricing: the price index is reused from the cache in a new Laravel 13 app. Such an app's cache gives no objects back (`cache.serializable_classes` is `false`), and the index was kept as one, so it was built from the pricing files on every request. It is now kept as plain arrays
- Tracking: when two workers save the same async job at once inside your own database transaction on PostgreSQL, the later one updates the row. Before, its update was lost and reported as "current transaction is aborted"
- Tracking: a row that another worker just saved is read from the primary database, not from a read replica that may not have it yet
- Tracking: a form-encoded request sent with Laravel's HTTP client (`Http::asForm()`) is read, so its model and options are stored. It was read as empty
- Exports: the `SpectraRequest` you get back from tracking keeps `media_storage_path`, `batch_id`, `expires_at` and its display attributes in `toArray()` after the call is exported. The export used to hide them on that row
- Media: when the media disk can't write a file, the failure is reported and the call is saved without a media path. Before, the call pointed at a file that wasn't there
- Dashboard: a video saved on your media disk can be played and downloaded after its expiry date, which is about the provider's own copy. It answered 410. The player shows only when a copy was saved
- Migrations: the first migration and the evaluation tables migration create each table that is missing. Before, they did nothing once their first table existed, so a run that failed halfway on MySQL left the other tables out for good
- Pruning: with a published config that has no `storage.media.disk` key, media files are deleted from the `local` disk, where they were stored
- Octane: the request transformer and the span builder you set in the config are built from the request's own app, not the one the worker booted with
- Docs: with a separate Spectra database, run plain `php artisan migrate`. The docs said `php artisan migrate --database=spectra`, which runs your app's own migrations on the Spectra database as well
- Docs: the tags example that wraps a job dispatch in `Spectra::withTags()` now tags the job, and the OpenTelemetry example that removes an attribute sends a valid list
- Shared dashboards: with `SPECTRA_DOMAIN` set and no `SPECTRA_DASHBOARDS_DOMAIN`, a viewer's page opened on the dashboard's domain is shown. On Laravel 13, which tries a route with a domain first, Spectra's own dashboard answered instead and the viewer got a 403

#### Removed

- OpenAI: Sora tracking (`/v1/videos`) and the dashboard's download of a Sora video from OpenAI. OpenAI shut the Videos API down on 2026-09-24. Recorded requests keep their costs, the models keep their prices, and saved videos can still be downloaded
- Testing: the `$responses` argument of `Spectra::fake()` and of `SpectraFake`'s constructor. It was never read
- The views `spectra::ai.layout` and `spectra::ai.openai`, an unused test page that no route served
- `spectra:pricing-sync` and its alias `spectra:pricing-scrape`. Reading the price feeds is now a maintainer script in Spectra's repository, run every 24 hours by a workflow that opens a pull request for review. Your app gets the reviewed prices from GitHub instead
- Config: `costs.feeds` (`SPECTRA_PRICING_FEED_LITELLM`, `SPECTRA_PRICING_FEED_MODELS_DEV`) and `costs.cache.ttl` (`SPECTRA_PRICING_CACHE_TTL`). The pricing index is kept until the prices change
- Config: the 3.x keys `costs.use_scraped_prices`, `costs.scraped_prices_path` and `costs.pricing` are no longer looked at

#### Upgrading

There is no migration. Follow the [upgrade guide](https://spectraphp.com/upgrade#from-4x-to-5); in short:

- Your app has to be on Laravel 13.5 or newer and PHP 8.3 first
- If you extend a Spectra model or command, see [Classes You Extend](https://spectraphp.com/upgrade#v5-attributes)
- Pricing: the download is on after you update, also with an older published `config/spectra.php`. Your servers then call `raw.githubusercontent.com` once a day. If they can't or shouldn't, set `SPECTRA_PRICING_URL=` in your `.env` file, and keep updating the package to get new prices
- Config: if your published `config/spectra.php` sets `costs.pricing_path`, `costs.cache.store` or `costs.cache.enabled` to something its env variable doesn't, move the value to `costs.catalog`. Spectra logs a warning once while an old key is still set. Settings made with the env variables need no change
- Commands: remove `spectra:pricing-sync` and `spectra:pricing-scrape` from deploy scripts and the scheduler. In a pricing file the sync wrote, delete the models you didn't price yourself: a model in your file replaces the catalog's, so it would keep its old price
- If your app caches its config, run `php artisan config:cache` again after updating, as a deploy normally does

## v4.5.1 - 2026-12-28

Updates the bundled pricing catalog from the price feeds (#33).

### What's Changed

* Update the pricing catalog by @github-actions\[bot\] in https://github.com/spectra-php/laravel-spectra/pull/33

**Full Changelog**: https://github.com/spectra-php/laravel-spectra/compare/v4.5.0...v4.5.1

## v4.5.0 - 2026-12-27

Spectra now tracks Perplexity. Run `composer update spectra-php/laravel-spectra` to get it.

#### Added

- Perplexity: the Agent API (`/v1/agent` and `/v1/responses`, streamed and background runs included), Sonar chat completions and embeddings are tracked as `perplexity`. The cost is the one Perplexity reports in the response, with its search and tool fees, so its models need no price in the catalog. The Orchestrator, Search, Decisions and Context APIs, and async Sonar requests, are not tracked

#### Upgrading

Nothing you must do: there is no migration, and a published `config/spectra.php` gets the new provider on its own, without republishing. If your app caches its config, run `php artisan config:cache` again after updating, as a deploy normally does.

- Perplexity: calls to `api.perplexity.ai` are recorded from this version on. To list the provider in your published config next to the others, add it under `providers`:
  
  ```php
  use Spectra\Providers\Perplexity\Perplexity;
  
  'providers' => [
      // ...
      'perplexity' => ['class' => Perplexity::class, 'name' => 'Perplexity'],
  ],
  ```
- Perplexity: to leave these calls out, set `'perplexity' => false` there instead
  
- Perplexity: a custom provider you registered under the `perplexity` key keeps winning over the built-in one. If yours handles `api.perplexity.ai` under another key, remove it, or keep it and set `'perplexity' => false`
  

## v4.4.7 - 2026-12-25

#### Added

- Anthropic: `claude-opus-5-6` ($4 / $20, fast mode $8 / $40) and `claude-sonnet-5-6` ($2 / $10), with their batch and cache prices
- Fireworks AI: `glm-5p4` ($1.40 / $4.40), and the routers `deepseek-v4p1-flash-1214-flex`, `deepseek-v4p1-flash-1214-flex-spot` and `minimax-m3p1-flash-spot`
- Mistral: batch prices for `zai-glm-5-4`, `mistral-5-flash` and `mistral-5-nano`, half their standard prices. Batch requests on them were billed at the standard price

#### Fixed

- Mistral: cached input on `zai-glm-5-4` is $0.18 per 1M tokens, was $0.14
- Mistral: batch output on `voxtral-small-latest` is $0.15 per 1M tokens, was $0.20
- `spectra:pricing-sync` no longer adds a batch price to a model that has none in the catalog. LiteLLM's cost map now lists half the standard price as the batch price of nearly every model, also those with no batch API, such as OpenAI's realtime and Codex models. A batch price the catalog has is still updated
- `spectra:pricing-sync` ignores a cached input price of $0 on the batch tier of a model with no cached input price, which billed cached tokens as free

#### Upgrading

- If you ran `spectra:pricing-sync` on or after December 22, 2026, run it again after updating: it replaces the batch prices it saved to your pricing file

## v4.4.6 - 2026-12-22

A review of the whole package. It corrects numbers that were wrong in some reports, keeps your app running in more cases where recording fails, and checks command and API input before acting on it. Run `composer update spectra-php/laravel-spectra` to get it.

#### Changed

- `spectra:prune` refuses an option that isn't a whole number and deletes nothing. A typo such as `--hours=7d` was read as a number, and `--hours=x` as `0`, which deletes every request
- `spectra:rebuild-stats` refuses a date it can't read, and `spectra:eval` a `--limit` below 1
- `spectra:pricing-sync` stops when `declined.json` isn't valid JSON, where it wrote every declined price before, and `--decline --dry-run` writes nothing. New embedding models from the feed are added as embedding models
- MCP server: a filter that isn't text, or a `trackable_type` without a `trackable_id` (or the other way round), is refused with a message the agent can act on
- Async jobs: the prompt Spectra remembers in the cache while a job runs is encrypted with your app key
- Shared dashboards: the `performance` widget reads each model's latest 2,000 successful calls for its latency percentiles, so it stays fast for a trackable with many calls. Failures still count every call
- Request ids: without an `X-Request-ID` header, every call of one request or job gets the same generated id, its trace id, instead of one each

#### Fixed

- `SpectraDailyStat`: its totals counted a request tracked for a user or another trackable twice when you didn't ask for one trackable
- `Spectra::costs()` and `Spectra::usage()`: a builder can be read more than once. A total read after a breakdown covered only part of the calls
- `getAiUsageForPeriod()` fills the prompt and completion tokens and the fastest and slowest latency, which were always 0
- Budgets: when spend is read from the requests instead of the daily stats, the cost of failed calls is left out, as everywhere else
- Alerts: messages use your `currency_symbol`, and link to the dashboard on its own domain when it has one
- Google: a Veo job that ends in an error is recorded as failed, with Google's message. Finished Veo videos are downloaded with your API key, so they can be stored, and the key is sent only to Google's own host. Counting tokens sends the key in a header instead of the URL
- ElevenLabs: speech is stored under the extension of the `output_format` in the URL, where it was always `.mp3`
- OpenAI: a function call in a streamed Responses API answer counts as a tool call
- Ollama and Google: an embedding call whose vectors were left out of the stored response no longer breaks its request page
- Tracking: a wrong option, a signed-in user that can't be looked up, or a response with bytes JSON can't hold no longer breaks the AI call or loses the record. `conversation_id` and `prompt_version` can be numbers
- Tracking: a status poll no longer replaces the trackable and the trace of the call that started the job
- Tracking: a listener of `RequestTracked` that throws no longer stops the export to your integrations
- Tracking: on PostgreSQL, a score, span or review item that can't be saved no longer breaks your app's own transaction
- Tracking: a provider class in the config that doesn't exist is reported, and the other providers still load. Under Octane, Spectra no longer holds on to the first request's container
- Review queues: a `prompt_version` filter written as a number in the config matches
- Evaluations: a scorer that returns an empty label, `NAN` or `INF` is skipped instead of ending the run, an evaluation that runs often no longer pushes others off the screen, and a run's cost covers all its examples
- Dashboard: the requests, traces, conversations and trackables lists answer a malformed filter with a clear error instead of a server error, an expired video answers 410, and a stored image keeps its own URL when an earlier one has none
- Dashboard: the top model on the Trackables screen is the one of the chosen period
- Shared dashboards: a score on a trace or conversation that also holds someone else's calls is left out. Totals of a long trace or conversation cover every call, and a guardrail's prompt is no longer shown as the user's message for Gemini calls with a JSON schema
- `spectra:prune --pause` also waits between chunks of scores, spans and review items
- `Spectra::fake()` applies `Spectra::withTraceId()`, `Spectra::withPricingTier()` and the other globals to the calls it records, and accepts `Spectra::redactUsing()`

#### Upgrading

- Nothing to change in your code. If a scheduled `spectra:prune` passes an option that isn't a whole number, correct it: the command now fails instead of guessing
- Totals you read with `SpectraDailyStat` go down if you track calls for users: they counted those calls twice

## v4.4.5 - 2026-12-21

#### Fixed

- OpenAI: `gpt-5.6-sol` was still billed at its promotional price ($4 / $20) after the promotion ended on November 30, 2026. Requests from December 1 bill at $5 / $30, with the batch, flex, priority, cache and above-272K prices to match
- OpenAI: Ultrafast requests on `gpt-6.2-astra` and `gpt-6.2-sol` were billed at the standard price. They now bill at the Ultrafast price ($24 / $120 and $6 / $30), and from March 1, 2027 at the regular Ultrafast price ($48 / $240 and $12 / $60)
- `spectra:pricing-sync` reads OpenAI's 12-hour cache write price, which it left out, so 12-hour writes on models added from the feed were billed at the 30-minute price (half)

## v4.4.4 - 2026-12-15

Updates the bundled pricing catalog from the price feeds (#29).

### What's Changed

* Update the pricing catalog by @github-actions\[bot\] in https://github.com/spectra-php/laravel-spectra/pull/29

**Full Changelog**: https://github.com/spectra-php/laravel-spectra/compare/v4.4.3...v4.4.4

## v4.4.3 - 2026-12-13

Updates the bundled pricing catalog from the price feeds (#28).

### What's Changed

* Update the pricing catalog by @github-actions\[bot\] in https://github.com/spectra-php/laravel-spectra/pull/28

**Full Changelog**: https://github.com/spectra-php/laravel-spectra/compare/v4.4.2...v4.4.3

## v4.4.2 - 2026-12-09

Updates the bundled pricing catalog from the price feeds (#27).

### What's Changed

* Update the pricing catalog by @github-actions\[bot\] in https://github.com/spectra-php/laravel-spectra/pull/27

**Full Changelog**: https://github.com/spectra-php/laravel-spectra/compare/v4.4.1...v4.4.2

## v4.4.1 - 2026-12-07

Updates the bundled pricing catalog from the price feeds (#25).

### What's Changed

* Update the pricing catalog by @github-actions\[bot\] in https://github.com/spectra-php/laravel-spectra/pull/25

**Full Changelog**: https://github.com/spectra-php/laravel-spectra/compare/v4.4.0...v4.4.1

## v4.4.0 - 2026-12-04

Spectra 4.4 adds an MCP server for coding agents and shows the installed version in the dashboard. Run `composer update spectra-php/laravel-spectra` to get it.

#### Added

- Dashboard: the top bar shows the installed Spectra version next to the logo, and a badge next to it when a newer release is out, linking to its release notes. The dashboard reads Spectra's public release list from Packagist at most once a day and sends nothing about your app. See [Version](https://spectraphp.com/dashboard#version)
- MCP server: coding agents such as Claude Code and Cursor can read what Spectra recorded through eight read-only tools: `search-requests`, `get-request`, `get-trace`, `get-conversation`, `get-costs`, `get-errors`, `get-overview` and `get-trackable`. `get-costs` answers questions such as "How much did we spend in September?", for one model, provider, trackable or tag, broken down by model, provider, trackable, day or month. It needs the `laravel/mcp` package (Laravel 12.41.1 or later), is off by default (`SPECTRA_MCP_ENABLED`), and every tool needs the `viewSpectra` gate. Agents start it with `php artisan mcp:start spectra`; `SPECTRA_MCP_WEB_ENABLED` also serves it over HTTP behind `auth:sanctum`. See [MCP Server](https://spectraphp.com/mcp)

#### Upgrading

- Nothing to do. The MCP server stays off until you install `laravel/mcp` and set `SPECTRA_MCP_ENABLED=true`

## v4.3.4 - 2026-12-03

Updates the bundled pricing catalog from the price feeds (#24).

### What's Changed

* Update the pricing catalog by @github-actions\[bot\] in https://github.com/spectra-php/laravel-spectra/pull/24

**Full Changelog**: https://github.com/spectra-php/laravel-spectra/compare/v4.3.3...v4.3.4

## v4.3.3 - 2026-12-01

Updates the bundled pricing catalog from the price feeds (#22).

### What's Changed

* Update the pricing catalog by @github-actions\[bot\] in https://github.com/spectra-php/laravel-spectra/pull/22

**Full Changelog**: https://github.com/spectra-php/laravel-spectra/compare/v4.3.2...v4.3.3

## v4.3.2 - 2026-11-30

Updates the bundled pricing catalog from the price feeds (#21).

### What's Changed

* Update the pricing catalog by @github-actions\[bot\] in https://github.com/spectra-php/laravel-spectra/pull/21

**Full Changelog**: https://github.com/spectra-php/laravel-spectra/compare/v4.3.1...v4.3.2

## v4.3.1 - 2026-11-27

Updates the bundled pricing catalog from the price feeds (#20).

### What's Changed

* Update the pricing catalog by @github-actions\[bot\] in https://github.com/spectra-php/laravel-spectra/pull/20

**Full Changelog**: https://github.com/spectra-php/laravel-spectra/compare/v4.3.0...v4.3.1

## v4.3.0 - 2026-11-23

Spectra 4.3 updates prices from public price feeds instead of scraping pricing pages. `spectra:pricing-sync` needs no key, and Firecrawl is no longer used. Run `composer update spectra-php/laravel-spectra` to get it.

#### Added

- `spectra:pricing-sync` saves the prices that differ from the bundled catalog, and new models, to your pricing file. It reads LiteLLM's cost map, a public price feed, for every provider in the catalog except Scaleway. It needs no key. A feed price that can't be right (ten times ours, a cached price above the input price, another column of the same row) is left out and reported, and a new model is added only when models.dev lists it at the same price. See [Syncing Prices from Feeds](https://spectraphp.com/pricing#syncing-prices)
- Together AI, Fireworks AI, DeepInfra and Cerebras: chat completions sent to `api.together.ai` (and `api.together.xyz`), `api.fireworks.ai`, `api.deepinfra.com` and `api.cerebras.ai` are tracked under the `together`, `fireworks`, `deepinfra` and `cerebras` providers, streamed or not. The catalog prices 92 of their models (16, 26, 48 and 2): the ones LiteLLM's cost map and models.dev list at the same price, not yet checked against the providers' pricing pages. DeepInfra reports each request's cost in `usage.estimated_cost`, and Spectra records that cost
- Anthropic: `claude-fable-5-2` ($8 / $40 per 1M tokens, cache reads $0.20, cache writes $10 and $16, batch at half)
- Google: `gemini-4-carbon` ($2 / $10, doubling on 1 December 2026, as Gemini 4 Argon does) and `gemini-4-neon` ($3 / $15), with batch, flex and priority prices. Gemini 4 Hydrogen gets its cached input price ($0.075) and batch, flex and priority prices
- OpenAI: `gpt-6.2-astra` ($8 / $40) and `gpt-6.2-sol` ($2 / $10), with batch, priority and above-272K prices. `gpt-5.6-cyber`, `gpt-6-cyber` and `gpt-6-astra-law` get their prices above 272K input tokens
- xAI: prices above 200K input tokens for Grok 4.3, 4.5, 4.6, 4.7, the three Grok 4.20 models, Grok Build 0.1 and Grok Code Fast 1, and batch prices for Grok 4.7
- Mistral: cached input prices for Pixtral Large, Devstral Medium, Devstral Small and Voxtral Small
- Dashboard: the Maintenance screen's Prices card has a **Recalculate costs** button. It prices the stored requests again from the catalog, so a request recorded at $0 before its model had a price, or at a price that was since corrected, gets the right cost, and it rebuilds the daily stats of the stored days. It writes the database only, never a pricing file. It asks you to confirm, and runs as a queued job when `spectra.queue.enabled` is on, or during the request when it is off; the card says which. Everyone sees the button; it works only for users the `manageSpectra` gate allows, and the card tells the others so. A request keeps its recorded cost when the provider reported it (OpenRouter, xAI, DeepInfra), when the catalog has no price for its model, or when the cost was made from something the request row doesn't keep. See [Recalculating Stored Costs](https://spectraphp.com/pricing#recalculating-costs)
- Dashboard: the Prices card's description is replaced by a question mark that opens the pricing docs
- `Spectra\Contracts\ReportsRequestCost`: a marker for a custom provider whose responses say what a request cost, so recalculating costs leaves its requests as recorded
- Config: `costs.feeds` (`SPECTRA_PRICING_FEED_LITELLM`, `SPECTRA_PRICING_FEED_MODELS_DEV`) holds the feed URLs, so you can read a mirror or a fixed commit of LiteLLM's file

#### Changed

- `spectra:pricing-scrape` is now an alias of `spectra:pricing-sync`: it reads the price feeds instead of the providers' pricing pages, and no longer calls Firecrawl. It syncs every provider the feed covers unless you name some; `--all` and `--url` are accepted and do nothing
- Config: `costs.firecrawl` and the `SPECTRA_FIRECRAWL_API_KEY`, `SPECTRA_FIRECRAWL_API_URL`, `SPECTRA_FIRECRAWL_TIMEOUT` and `SPECTRA_SCRAPE_PROVIDERS` variables are no longer read
- Pricing: the daily check of the bundled catalog reads the price feed instead of scraping the providers' pricing pages. Scaleway, which the feed doesn't cover, is updated by hand. See [Scheduled Price Updates](https://spectraphp.com/pricing#scheduled-price-updates)
- Pricing: the bundled catalog and the pricing file `spectra:pricing-sync` writes are compact JSON, one model per line, and the catalog no longer carries the maintainers' notes on each provider. It is 155 KB instead of 430 KB, and a price change is still a one-line diff
- OpenRouter: its prices are no longer in the catalog. OpenRouter sends the cost of every request in the response, and Spectra records that cost, for every model it offers and not only the 32 the catalog listed. An OpenRouter model is now recorded under the id you called it with (`anthropic/claude-sonnet-4.5`), not a display name (`Claude Sonnet 4.5`), and a response without a cost is recorded at $0
- Dashboard: lists work from the keyboard. A sortable column heading is a button that says which way its column is sorted, and a row that opens a page can be reached with Tab and opened with Enter. Dialogs keep focus inside while they are open, close on Escape and put focus back on what opened them

#### Fixed

- OpenAI: `gpt-6-rosalind` was priced $15 / $75 instead of $10 / $50. Cached input is $1 (was $1.50), cache writes are $12.50 and $25 (were $18.75 and $37.50), and above 272K input tokens it is $20 / $75 (was $30 / $112.50)
- Mistral: `mistral-large-latest` bills as Mistral Large 4 ($0.70 / $2.10) instead of Mistral Large 3 ($0.50 / $1.50), which keeps its price as `mistral-large-2512`. `voxtral-mini-tts-latest` bills as Voxtral TTS 3 ($13 per 1M characters) instead of $16, and the 26.03 model keeps its price as `voxtral-mini-tts-2603`
- Google: `gemini-3.5-flash-lite` batch cached input is $0.015 (was $0.02)
- Dashboard: the favicon was missing in an installed copy of the package, because the folder that holds it was left out of the package archive
- Dashboard: after a filter, the period or the page was changed quickly, a slow answer to the earlier request could replace the newer one. Each screen now keeps only the answer to its latest request, and nothing is loaded for a screen you have left
- Dashboard: a number with four or more decimals got thousands separators inside its fraction (`1,234.56,789`)

#### Upgrading

Nothing you must do: there is no migration, and a pricing file `spectra:pricing-scrape` wrote keeps working. A script that calls `spectra:pricing-scrape` keeps working too, but it now reads the feeds: it no longer needs a Firecrawl key, it ignores `--url`, and it can't refresh Scaleway. You can delete the Firecrawl variables from your `.env` file and the `costs.firecrawl` block from a published config file. A published config file gets the `costs.feeds` defaults on its own. OpenRouter requests recorded before the upgrade keep the display name of their model, so for a while the dashboard lists the same OpenRouter model under two names; to keep pricing a response that carries no cost, add an `openrouter` section to your own pricing file. If your app calls Together AI, Fireworks AI, DeepInfra or Cerebras, those calls are now tracked: set `'together' => false` (or the other slugs) under `providers` in `config/spectra.php` to keep one untracked, and remove a custom provider you registered for the same host.

## v4.2.0 - 2026-11-17

Spectra 4.2 lets you set a trackable's budget from the dashboard. Run `composer update spectra-php/laravel-spectra` to get it.

#### Added

- Budgets: a trackable's page on the dashboard has a Budget card. It shows each limit of the budget with what is used against it, whether the budget was set in code or on the dashboard. Users the `manageSpectra` gate allows can set, change, switch off and remove the budget there: one row per limit, with a type (spend in your currency, tokens or requests), a period (per day, week, month, or all time) and an amount. It is the same budget `configureAiBudget()` sets, so the app enforces what the card saves. See [Setting Budgets from the Dashboard](https://spectraphp.com/budgets#dashboard)
- Dashboard: the trackables and users lists mark everyone whose budget is switched on with a Budget badge
- Config: `dashboard.budgets` (`SPECTRA_DASHBOARD_BUDGETS`, on by default). Set it to `false` to keep budgets in your code only; the card then shows the budget read-only

#### Upgrading

Nothing to do: there is no migration. Changing a budget from the dashboard needs the `manageSpectra` gate, which allows only the `local` environment unless you define it.

## v4.1.2 - 2026-11-17

Updates the bundled pricing catalog from the providers' pricing pages (#17).

### What's Changed

* Update the pricing catalog by @github-actions\[bot\] in https://github.com/spectra-php/laravel-spectra/pull/17

**Full Changelog**: https://github.com/spectra-php/laravel-spectra/compare/v4.1.1...v4.1.2

## v4.1.1 - 2026-11-11

Updates the bundled pricing catalog from the providers' pricing pages (#15).

### What's Changed

* Update the pricing catalog by @github-actions\[bot\] in https://github.com/spectra-php/laravel-spectra/pull/15

### New Contributors

* @github-actions\[bot\] made their first contribution in https://github.com/spectra-php/laravel-spectra/pull/15

**Full Changelog**: https://github.com/spectra-php/laravel-spectra/compare/v4.1.0...v4.1.1

## v4.1.0 - 2026-11-09

Spectra 4.1 adds refresh buttons to the dashboard's cards and a model filter to the costs screen. Run `composer update spectra-php/laravel-spectra` to get it.

#### Added

- Dashboard: the stats cards have a refresh button in their header that reloads the card in place, without the loading skeletons: the arrows spin and the card fades while it loads, then a check shows for a moment. On the Overview (alerts, requests over time, breakdown, top models, recent requests, performance and scores), Costs, a trackable's page and Errors. Cards that read the same data update together. The refresh button in the top bar still reloads the whole screen
- Costs: a model filter next to the period narrows every number and card on the costs screen to one model. It lists the models called in the period, grouped by provider, and the same model id from two providers is two choices. The filter is kept in the URL. `GET /api/costs` takes `model` and an optional `provider` (without it, every provider's calls of that model count), and its answer lists the period's models as `models`

#### Fixed

- Dashboard: on a trackable's page, the Cost and Requests tabs of the trend card each show their own chart after switching tabs. Chart.js set the chart's visibility itself when a chart was redrawn, which could show the hidden chart or neither
- Costs: "Models used" says "From 1 provider", not "From 1 providers"

## v4.0.1 - 2026-11-09

Spectra 4.0.1 adds prices for new OpenAI, Google and fal.ai models, and the bundled prices are now checked against the providers' pricing pages every 24 hours. Run `composer update spectra-php/laravel-spectra` to get them, then restart your queue workers, Horizon or Octane.

#### Added

- Pricing: the bundled catalog is checked against every provider's pricing page every 24 hours. Changes are reviewed against the provider's page and released as a patch version. See [Daily Price Updates](https://spectraphp.com/pricing#daily-price-updates)
- OpenAI: GPT-6 Cyber (`gpt-6-cyber`), $20 / $100 per 1M tokens, $2 cached input, $25 / $50 cache writes
- Google: Gemini 3.5 Transcribe (`gemini-3.5-transcribe`, $2 / $12 per 1M tokens) and Gemini 3.5 Transcribe Live (`gemini-3.5-transcribe-live`, $3.50 / $21)
- Google: Gemini Omni 1.2 Flash (`gemini-omni-1.2-flash`), $1.50 / $9 per 1M tokens. Like Omni 1.1, video output tokens are billed at the text output price
- Google: Gemini 2.5 Flash Native Audio Preview (`gemini-2.5-flash-native-audio-preview-12-2025`), $0.50 text / $3 audio input and $2 text / $12 audio output per 1M tokens
- fal.ai: Z-Image Turbo (`fal-ai/z-image/turbo`), $0.005 per megapixel

#### Changed

- `spectra:pricing-scrape` skips more extraction mistakes. A new model is only added when the page prints its id, one of the provider's handlers bills its kind of model (fal.ai's speech and 3D models are skipped), and, when billed per unit, its price is within 10 times of the catalog's prices for that unit. A token price the page prints per minute, second, image or page, or labels as another modality ("$12.00 (audio)"), is ignored. Models priced per option (fal.ai video `variants`) keep their prices and are edited by hand. The extraction asks each row for a new `kind` field

#### Fixed

- Docs: heading links land on their heading, and links keep clean URLs

## v4.0.0 - 2026-11-06

#### Added

- Pricing: the catalog is a JSON file bundled with the package, `resources/pricing/catalog.json`, generated from the providers' pricing pages with `spectra:pricing-scrape` and reviewed before each release. Each provider's section holds its currency, pricing pages, tool call prices, notes and models, and a fal.ai video model lists its per-resolution prices as `variants`. To bill with prices of your own, point `SPECTRA_PRICING_PATH` at a file in the same format: a model in it replaces the bundled model with the same id, and every other model keeps its bundled price. `spectra:pricing-scrape` writes that file, and a provider only your file has is scraped and rewritten whole
  
- Pricing: the lookup's index is kept in your cache store (`costs.cache`, `SPECTRA_PRICING_CACHE`, on by default) and rebuilt when a pricing file changes, when the package is updated and after `spectra:pricing-scrape` writes a file, so the files aren't parsed on every request. A cache that can't be read or written logs a warning once and the index is built from the files
  
- Scores: `Spectra::score('helpful', true, traceId: $id)` records user feedback, a model's judgement or a reviewer's label on a call, a trace or a conversation. A yes/no, a number or a category; with a comment, its source (`ScoreSource::User`, `Model`, `Annotation`, `Api`), the user who gave it, and metadata. Without a target it scores the current trace
  
- Scores: the Overview has a Scores card (share of yes, average, top labels per score name), and the request, trace and conversation pages list their scores. `ScoreRecorded` fires for every saved score, and `spectra:prune` deletes old scores with the requests
  
- Testing: `Spectra::fake()` keeps scores in memory; `assertScored()`, `assertNotScored()` and `getScores()`
  
- Alerts: rules in `spectra.alerts.rules` watch the error rate, p95 or average latency, spend or call count over a window, for the whole app or one provider or model. `php artisan spectra:check-alerts` (schedule it) notifies email, a Slack webhook and a JSON webhook when a rule fires, again after `cooldown` minutes, and when it recovers, and dispatches `AlertTriggered` / `AlertResolved`
  
- Redaction: with `storage.redaction.enabled` (`SPECTRA_REDACTION_ENABLED`), emails, card numbers (Luhn-checked), API keys and bearer tokens, IP addresses and phone numbers are masked as `[REDACTED:email]` and so on in stored request and response bodies, error messages, span attributes and score comments, before anything is saved or queued. Pick the built-in patterns, add your own regexes under `custom`, or a callback with `Spectra::redactUsing()`
  
- Payload sampling: `storage.sampling.rate` (`SPECTRA_PAYLOAD_SAMPLE_RATE`, default 1) stores request and response bodies for only that share of traces, all calls of a trace together, while every call is still recorded with its tokens, cost and latency. Failed calls keep their bodies (`keep_failures`). The request page says when a body wasn't stored
  
- Prompt versions: `Spectra::withPrompt('support-answer', 'v3', fn () => ...)` tags every AI call inside the callback with a prompt template and its version (or pass `prompt_name` / `prompt_version` to `track()`, or call `$context->usingPrompt()`). The dashboard's Prompts screen compares versions on calls, error rate, average cost, tokens and latency, and scores, and the requests list filters by prompt
  
- Tools: `Spectra::tool('get_weather', fn () => ..., $arguments, id: $callId)` runs a tool the model asked for as a `tool` span of the trace, timed exactly, with its arguments and result (stored with `store_prompts`, and sampled and redacted like request bodies). `Spectra::fake()` remembers tool runs; `assertToolCalled()`
  
- Tool spans: with `tracking.tool_spans` (`SPECTRA_TOOL_SPANS`, off by default), a call that sends tool results back to the model records a span per tool, from the end of the previous call to its start, read from OpenAI Chat Completions and compatible APIs, the OpenAI Responses API, Anthropic and Gemini request bodies, streamed or not. The trace timeline draws tools with their arguments and result, and OpenTelemetry exports them as `execute_tool {name}`
  
- Error grouping: each failed call is saved with a fingerprint of its provider, status, error type and message, without the ids, numbers, URLs, emails, masked keys and model names that change from call to call. The dashboard's Errors screen lists the groups with their failures, share, daily trend, models and first and last seen; the requests list filters by group, and a failed call links to the calls that failed the same way. `spectra:group-errors` groups failures saved before the new migration
  
- Annotation queues: queues in `spectra.annotations.queues` name the scores reviewers give (yes/no, a number in a range, or one of a set of options), and can sample a share of the traces whose calls match a filter. Traces are also queued with `Spectra::queueForReview()` or from a trace's page. The dashboard's Review screen shows each queue's progress and walks reviewers through its traces, saving their labels as Annotation scores. Reviewing needs the new `annotateSpectra` gate, which follows `viewSpectra` unless you define it. `spectra:prune` deletes old queue items, and the fake gets `assertQueuedForReview()`
  
- Evaluations: `Spectra::dataset('refund-questions')->add($input, expected: $output)` builds datasets of examples, also from a call's page or with `addRequest()`. A class that extends `Spectra\Evaluations\Evaluation` names a dataset, the code to run on each example and its scorers (closures, or the built-in `ExactMatch` and `Contains`); `php artisan spectra:eval` runs it, each example in a trace of its own tagged `eval`, and saves the run with every output and score. The dashboard's Evals screen lists the runs and compares two runs example by example, and its Datasets screen lists the datasets and their examples, creates, renames and deletes datasets, and adds, edits and deletes examples, as text or JSON
  
- Dashboard: the requests, traces, conversations and trackables lists filter by trackable type, so you can look at only the calls attributed to a `User`, a `Team` or any other model you attribute calls to. The filter offers the types actually stored, named by their class or morph alias
  
- Dashboard: a Users screen lists only users (trackables whose model is authenticatable), next to the Trackables screen that lists them all. The costs screen's Top users card shows only users too, no longer teams, conversations and other trackables, and links to the new screen
  
- Dashboard: the screens moved to a sidebar on the left that collapses to icons, and the top bar holds the actions: pause and resume recording, refresh, review, maintenance and dark mode
  
- Conversations: `Spectra::forConversation($chat, turn: 3)` puts every call tracked after it in the conversation and turn, however it is tracked (the HTTP client, the OpenAI SDK, Laravel AI, Prism), until the request or job ends. Before, only calls made with `Spectra::track()` or `Spectra::stream()` could be given a conversation
  
- Dashboard: the Overview has an Alerts card (each rule's value now and whether it is firing) and a Performance card (each model's error rate and p50/p95/p99 latency, and median time to first token)
  
- Dashboard: a Maintenance screen (the wrench icon) shows what is stored and runs the upkeep: prune old data with a count of what would be deleted before you confirm, pause and resume recording, and rebuild the daily stats. Prunes and rebuilds run as queued jobs on Spectra's queue. Its Prices card is read-only (the bundled catalog, your own pricing file and the cache): the dashboard runs in production, so prices are checked and written only with `spectra:pricing-scrape`
  
- Dashboard: a Playground screen lists what you've sent from it, one row per request with its runs grouped, and lets you write a new request for any built-in chat provider, or open a stored call from any request's page, change its messages, model, settings or whole body, send it to the provider again, and compare the reply, cost, tokens and latency with the original. Each saved run opens at its own address, with its original and the latest 20 runs that belong with it. A request's page lists the runs started from it, and the requests list marks runs with a **Run** badge. Each run is a real, tracked call tagged `playground`, so it's off by default (`dashboard.playground.enabled`, `SPECTRA_PLAYGROUND_ENABLED`) and needs the `manageSpectra` gate. Works with OpenAI, Anthropic, Google, Groq, xAI, Mistral, OpenRouter, Cohere and Ollama
  
- Dashboards: read-only pages you design and share with someone outside Spectra, such as a customer who wants to see their own usage. Choose the widgets (the Overview's headline numbers, requests over time, breakdown, top models, recent requests, performance and scores, plus cost over time and budget) and a trackable, on the new Dashboards screen or with `Spectra::dashboard()->create()`, `delete()` and `list()`. A dashboard can also link to pages for the viewer's own requests, traces, conversations, errors and costs (`sections`). Viewers log in through your app and see only their own data; system prompts and raw bodies are never shown, message text only with `show_messages`, and costs only with the Costs page. Off by default (`dashboards.enabled`, `SPECTRA_DASHBOARDS_ENABLED`), and designing one needs the `manageSpectra` gate. The fake gets `assertDashboardCreated()` and `assertDashboardDeleted()`
  
- `spectra:pricing-scrape` prints the page line each changed price was confirmed on, to check it against without opening the page
  
- Dashboard: the maintenance actions need the new `manageSpectra` gate (local-only by default) and the `dashboard.maintenance` option (`SPECTRA_DASHBOARD_MAINTENANCE`, on by default)
  
- `spectra:pause` and `spectra:resume`: while paused, AI calls keep working but no request, span, score or media is stored. Each request or job reads the flag once, and a long-running process every 5 seconds
  
- Ollama: the legacy `POST /api/embeddings` endpoint is tracked too, as an embedding request at $0 like `/api/embed`. It was skipped altogether
  
- Costs: a model that is missing from its provider's pricing catalog is reported instead of silently costing $0. Spectra logs a warning once per process for each such model, and the dashboard's Overview says under the spend total how many successful calls in the period were recorded at $0 for want of a price, and names the models. Providers without a catalog (Ollama) stay quiet, as do costs the provider reports itself (OpenRouter)
  
- Dashboard: `dashboard.read_from_rollups` (`SPECTRA_DASHBOARD_READ_FROM_ROLLUPS`, on by default) and `dashboard.exact_row_limit` (`SPECTRA_DASHBOARD_EXACT_ROW_LIMIT`, 50000), see [Running at High Volume](https://spectraphp.com/production)
  
- Requests list: a `cursor` parameter and `next_cursor` in the answer read the next page without an offset. `total_is_estimate` and `sorted_within_latest` say when a large table changed an answer; the traces and conversations lists have `total_is_estimate` and an `estimated` summary, and `ModelPerformance` has `sampled`
  
- `spectra:prune --payload-hours=` deletes request and response bodies sooner than their calls, and `--pause=` waits between chunks
  

#### Changed

- Dashboard: built with Tailwind CSS 4, so it needs Safari 16.4, Chrome 111 or Firefox 128 or newer. The layout is unchanged; some status and badge colours (green, amber, red) shift slightly with Tailwind's new palette
  
- Pricing: the PHP pricing classes (`Spectra\Pricing\OpenAIPricing` and the rest), `ProviderPricing::define()` and `populate()`, the `costs.pricing` config map and the `costs.use_scraped_prices` and `costs.scraped_prices_path` keys are gone; prices come from the bundled catalog and `costs.pricing_path`. `spectra:pricing-scrape` writes to `SPECTRA_PRICING_PATH` (default `resources/spectra/pricing.json`), and written to the bundled catalog itself (`composer pricing-scrape` in the package repository) it rewrites each scraped provider whole, keeping its notes (see the upgrade guide)
  
- `RequestContext::$id` is the id the call is saved under (a UUID), so code inside `Spectra::track()` can score the call before it is saved. It used to be a separate ULID that was never stored
  
- `spectra:install` without a terminal (`--no-interaction`, a Composer script) publishes the new migrations and no longer runs them, so it can sit in your app's `post-update-cmd` scripts. (see the `spectra:install` docs)
  
- Dashboard: the Overview, Costs, Trackables, trackable pages and Errors screens read the daily stats instead of scanning `spectra_requests`, unless a filter needs individual calls. Numbers are unchanged, except that days whose requests were pruned stay in the totals. A list without such a filter no longer runs `COUNT(*)` over the period, and every list reads its filter options from the latest calls instead of the whole table
  
- Dashboard: past `dashboard.exact_row_limit` calls in a period, the traces and conversations lists show the latest ones with estimated totals, and the requests list sorts the latest calls by cost, tokens or latency. Below it, every number stays exact
  
- Performance card: each model's percentiles cover its latest 2,000 successful calls, read in one query, instead of a count and a sorted lookup per percentile over all of them
  
- Errors screen: a group's models are counted from its latest 1,000 failures
  
- Saving a call takes one commit instead of a commit per statement, and fewer statements: 6 instead of 11 for a call with a trackable
  
- Request and response bodies are stored in `spectra_request_payloads`, apart from the calls. `$request->request` and `$request->response` work as before; rows saved before keep their bodies where they are
  
- New trace ids are UUIDv7, so saving a call appends to the trace index instead of splitting a random page of it
  
- Budgets read spend from the daily stats, so the cost of a check no longer grows with a user's history, a total limit no longer resets when old calls are pruned, and a failed call's cost no longer counts
  
- `spectra:rebuild-stats` adds up each day in the database and replaces it in one transaction, at 12,600 rows/s on MySQL and 33,100 on PostgreSQL where it did 150 and 137
  
- `spectra:prune` deletes oldest first with one short statement per table
  

#### Fixed

- Tracking: a long streamed call that arrives all at once, as it can through a buffering proxy, is saved without a tokens per second. Its rate overflowed the column on PostgreSQL and strict MySQL, so the insert failed and the call was lost
  
- Dashboard: every price uses one format: two decimals from $1 (`$1,234.56`), four below (`$0.0579`, `$0.0007`), and `<$0.0001` for less, with the exact amount on hover. Tiny costs no longer show in e-notation (`$1.8e-8`), and the cost charts' axes and tooltips use the same format
  
- Dashboard: hints and cut-off names (a trace's request URL, model names, error messages, ids) show in the dashboard's own tooltip instead of the browser's `title`, which was slow, unstyled and hard to read in dark mode. A name shows its tooltip only when it is cut off
  
- Dashboard: the trace timeline keeps a sub-cent cost (`$0.0000054`) inside its column, and a call nested in a span shows its full model name
  
- Dashboard: the page of a Replicate image call opens and shows its images. Its output is a URL or a list of URLs, which made the page answer with a 500 unless the images were stored on the media disk
  
- Dashboard: a trackable's model tables show each model's provider logo, with one row per provider when the same model ran on two providers. The API left the provider out, so the logo never showed and searching those tables by provider found nothing
  
- Dashboard: moving between the calls of a trace keeps the video card's expiry and the Expires countdown right for the call shown, and the Payload card opens on a tab that has something to show when a call has no response or no request
  
- Conversations: a turn's message and reply come from the call the user saw, not from side calls made in the same turn. A guardrail or judge that asks for structured output (JSON schema or JSON mode on OpenAI, Anthropic, Gemini, Ollama and compatible APIs) and a query rewriter are passed over when the turn has a streamed call or one that offers tools, so a turn no longer shows the guardrail's prompt with the whole history and its JSON verdict
  
- Spans: a queued job whose parent request or job made no AI call no longer hangs off a span that was never saved, which drew it as a second root of the trace and showed the missing parent as an incoming `traceparent`. The job now also saves the spans it came from (see Root spans in the usage docs)
  
- Tracking: a client's `X-Request-ID` header, a conversation id, a prompt name or version and a tag name longer than their columns are cut to fit (255, 255, 100, 50 and 255 characters), where before the insert failed on MySQL and PostgreSQL and the call was lost, so a client could keep its calls out of the stats and budgets with a long header. A tag that can't be saved no longer keeps the call out of the daily stats, budgets and exports either
  
- Tracking: `Http::withAITracking()` and `Http::withoutAITracking()` are registered whether Spectra is enabled or not, so `SPECTRA_ENABLED=false` no longer breaks the call sites that use them (they record nothing). Both also work on a pending request now, after `withHeaders()`, `withToken()` and the like, where they threw a "Method not found" error
  
- Storage: with `store_system_prompts` or `store_tools` off, the `instructions` and `tools` the OpenAI Responses API echoes in its response are removed from the stored response too; before, only the request body was filtered, so the system prompt was still stored with the response
  
- Dashboard: playing a text-to-speech request's audio inline answered 500 (only the download worked), because the route's optional `{action}` segment had no default in the controller
  
- Tracking: the error message of a failed call or span is stored without URL query strings and with API keys masked, whether redaction is on or not. A connection error quotes the request URL, and Google's key travels in it as `?key=…`, so the key ended up in `error_message`, on the dashboard and in the OpenTelemetry export
  
- Config: under a `config/spectra.php` published before 4.0, the new nested keys (`storage.sampling`, `storage.redaction`, `tracking.tool_spans`, `dashboard.maintenance`) are filled in from the package defaults, so `SPECTRA_REDACTION_ENABLED`, `SPECTRA_PAYLOAD_SAMPLE_RATE`, `SPECTRA_TOOL_SPANS` and `SPECTRA_DASHBOARD_MAINTENANCE` work without publishing the config again. The same now holds for the keys 2.0 added (`storage.store_request_data`, `tracking.trace_per_request`, `tracking.use_traceparent`, `tracking.propagate_tags`, `costs.exchange_rates`), which a config published under 1.x never got
  
- Traces: `spectra_requests.trace_id` is a string column of up to 64 characters, like the spans and scores tables. On PostgreSQL it was still a UUID column, so a call made under `Spectra::withTraceId('order-12345')` wasn't saved, and the scores of a conversation's or a prompt's traces were missing from those screens because the query compared a string column to a UUID one. The new `change_trace_id_to_string_on_spectra_requests_table` migration changes it; a trace id longer than 64 characters is cut
  
- Budgets: `spectra_budgets.budgetable_id` is a string column, like the trackable ids. On PostgreSQL it was still a UUID column, so `configureAiBudget()->save()` on a model with an integer or ULID key failed with `invalid input syntax for type uuid` and the budget middleware let that model's calls through unchecked. The new `change_budgetable_id_to_string_on_spectra_budgets_table` migration changes it
  
- Tracking: an async job the provider reports as failed inside an HTTP 200 (a Replicate prediction or an OpenRouter video that ends `failed`, and now an OpenAI background response that ends `failed`, which wasn't recognised before) counts as a failed request everywhere. It keeps its `200` status code and is stored with the provider's error, as before, but `SpectraRequest::failed()` and `isFailed()`, the dashboard's counts and error rates, the Errors screen, the alerts, `Spectra::usage()`, the daily stats and the exported `is_failed` attribute all treated it as a success, so a failed job showed as a successful $0 call and never reached its error group. One rule now decides, as `SpectraRequest::SUCCESSFUL_SQL` / `FAILED_SQL` and the `successful()` / `failed()` scopes: a 2xx status and no recorded error. The status badge of such a call is red (see the upgrade guide)
  
- Streaming: a stream that breaks off before its end (the connection drops, the provider stops sending) is recorded as a failed request, with the status code the response had, the usage read so far and the exception as its error. It was recorded as a successful `200` call with zero usage, so error-rate alerts never saw it and the tokens the provider billed went missing. A one-pass response body the app couldn't read to the end is recorded as a failure too, not as an empty answer
  
- Streaming: `Spectra::stream()` records a stream that throws inside the loop when the tracker is released without `finish()`, and the new `fail($exception)` records it at once. Before, the documented loop lost the whole call on a mid-stream exception when it wrapped a stream Spectra also tracked on its own, because the wrapper had claimed the call and the middleware stayed silent for it
  
- Streaming: a tracked stream the app hasn't started reading is no longer taken over by an unrelated `Spectra::stream()` started in the meantime, which recorded the manual stream under the tracked stream's provider, model and endpoint and left the tracked stream unrecorded. A stream is offered to a wrapper only while its body is being read
  
- Pricing file: an entry in your pricing file for a bundled model keeps that model's `pricing_unit` and `type` when it leaves them out, and is skipped with a warning when it names a different unit. Before, a hand-written entry without `pricing_unit` turned a per-minute or per-image model (`whisper-1`, `dall-e-3`) into a token model, so every call to it was billed at $0 with no warning
  
- Google: Imagen has no price because Google shut the Imagen models down and removed them from the pricing page; a `:generateImages` call is still recorded, and is now reported as unpriced instead of looking like a free call
  
- Dashboard: the Traces and Conversations screens, a trace's and a conversation's page and the request page say the trace migrations are missing until they run, like the Prompts and Errors screens do. They answered 500 (`no such column: started_at`) for every trace, conversation and, with a trace per request, every request page, although calls are recorded without those columns until the migration runs
  
- Traces: a trace id that isn't a UUID is found again on PostgreSQL once the trace id migration ran (`forTrace()`, the trace page, the requests list's search and the traces search). The guard that kept non-UUID ids away from the old uuid column stayed on after the column became text, so those traces showed as not found
  
- Budgets: a warning or critical threshold set to `0` is off, as the docs say. It fired at 0% on the first request of every period, so a budget with `warningThresholdPercentage(0)` sent a bogus warning for a user with no spend, and `criticalThresholdPercentage(0)` made the critical alert fire at once and the warning never
  
- Budgets: reporting the spend of a saved request reads the budget once and then only the spend the budget's cost limits compare against (one query per set limit), instead of an existence check, the budget again and eleven aggregates including two sums over the trackable's whole history. For a user with a daily limit, a saved call costs three queries instead of fourteen
  
- Tracking: the trackable's key is bound as a string wherever requests, daily stats and budgets are looked up by it, so MySQL uses the index on the string `trackable_id` column instead of comparing every row as a number
  
- Relations: `aiRequests()`, `aiBudget()` and `activeAiBudget()` on a model with an integer key compare it with the string `trackable_id` and `budgetable_id` columns as a string, when the relation is loaded, eager loaded with `with()`, and in `has()`, `whereHas()` and `withCount()`. On PostgreSQL, `User::with('aiRequests')` and `withCount('aiRequests')` failed with `operator does not exist: character varying = integer`, and MySQL compared every row of the type as a number instead of using the index
  
- Tracking: a saved request is looked up once, by its response id and row id together, and a response without an id (speech, images) is inserted without a lookup, where every write ran two lookups first. An ordinary call no longer reads the async job cache either: only a poll, which carries no body or names no model, does
  
- Storage: inline files in a request body (`data:` URIs, such as the base64 image of a vision prompt) are stored as `[stripped]`, like binary data in responses. A vision call with a 1 MB image stored a 1.35 MB row, written in the request path
  
- Azure OpenAI: an image generation, speech or transcription call to a deployment is recorded under the deployment's name when the response names no model (`dall-e-3`, `tts-1`), so it is priced; it was recorded as `unknown` at $0. Chat and embedding calls keep taking the model from the response
  
- Daily stats: `spectra_daily_stats` adds cost and latency for successful requests only, like every live query. It added every request's cost and latency, failed ones included, so after a prune the retained history over-reported spend and latency where calls failed; `avg_latency_ms` and `getAggregatedStats()` divide by the successful count. Run `spectra:rebuild-stats` once to correct the stored rows (see the upgrade guide)
  
- Tracking: a call tracked inside your app's database transaction on the same connection no longer writes the daily stats until that transaction commits. Two transactions tracking two models in opposite orders could deadlock on those rows, which rolled back your app's work on MySQL and left your app's next queries failing on PostgreSQL, and a long transaction held up every call of that model. A failed save can no longer abort your transaction either
  
- Daily stats: the rows of calls without a trackable could be created twice under load, because a unique index treats NULLs as different. Totals stayed right, but rows piled up. Each row is now one atomic upsert on a key, and a retried job no longer touches a row with float noise
  
- Tracking: a queued job that died between saving a call and adding it to the daily stats left the call out for good, since its retry found the row and added nothing. They now commit together
  
- Requests list: calls of the same second can no longer move between pages
  
- Dashboard: the groups in the Overview's and Costs screen's breakdowns come back in a stable order
  
- A model name over 100 characters no longer loses its daily stats on MySQL and PostgreSQL
  

#### Upgrading

- High volume: `php artisan spectra:install` publishes and runs `add_stat_key_to_spectra_daily_stats_table`, `drop_redundant_indexes_from_spectra_requests_table` and `create_spectra_request_payloads_table`. On PostgreSQL the first one blocks writes to `spectra_daily_stats` while its indexes build, so run it in a quiet moment or after `spectra:pause`. None of them touches the data in `spectra_requests`, and nothing breaks before they run: calls are counted the old way, bodies stay on the row, and the screens read the requests
  
- Daily stats: run `php artisan spectra:rebuild-stats` once after that, and after importing or seeding rows yourself, since the screens read the stats now. See [The Screens Read the Daily Stats](https://spectraphp.com/upgrade#v4-rollups)
  
- If you read `request` or `response` with raw SQL, read `spectra_request_payloads` for new calls too. If you filter on `batch_id` alone, add that index back yourself
  
- Playground: nothing to do. It stays off until you set `SPECTRA_PLAYGROUND_ENABLED=true`
  
- Pricing: if you extended a pricing class, wrote one for a custom provider or billed with the scraped prices file, move the prices to a pricing file and set `SPECTRA_PRICING_PATH`. A published config that still lists `costs.pricing` logs a warning once per process; with `use_scraped_prices` on, its `scraped_prices_path` is read until you set `SPECTRA_PRICING_PATH`. Set `SPECTRA_PRICING_CACHE=false` to parse the pricing files once per process instead of caching the index
  
- Scores: run `php artisan spectra:install` to publish and run the new `create_spectra_scores_table` migration. Until you do, `Spectra::score()` returns `null` and logs a warning once per process; tracking is not affected
  
- Prompt versions: the same command publishes and runs `add_prompt_columns_to_spectra_requests_table`. Until it runs, calls are saved without their prompt and a warning is logged once per process
  
- Error grouping: the same command publishes and runs `add_error_fingerprint_to_spectra_requests_table`; then run `php artisan spectra:group-errors` once to group the failures saved before it
  
- Annotation queues: the same command publishes and runs `create_spectra_annotation_items_table`. Until it runs, no trace is queued for review and a warning is logged once per process
  
- Evaluations: the same command publishes and runs `create_spectra_evaluation_tables`, for datasets and evaluation runs
  
- Dashboards: the same command publishes and runs `create_spectra_dashboards_table`, `add_sections_to_spectra_dashboards_table` and `drop_show_costs_and_require_trackable_id_on_spectra_dashboards_table`. Until it runs, the Dashboards screen asks you to and `Spectra::dashboard()` fails with a database error. Nothing else changes, because dashboards are off by default
  
- Budgets: the same command publishes and runs `change_budgetable_id_to_string_on_spectra_budgets_table`. Run it before you rely on budgets on PostgreSQL for models with integer or ULID keys
  
- Traces: the same command publishes and runs `change_trace_id_to_string_on_spectra_requests_table`. Run it before you call `Spectra::withTraceId()` with ids that aren't UUIDs on PostgreSQL
  
- `spectra:install` without a terminal no longer runs the migrations it publishes: run `php artisan migrate` after it in deploy scripts
  
- Dashboard: the maintenance actions need the new `manageSpectra` gate, which allows only the `local` environment unless you define it. Reviewing traces and creating or changing datasets need `annotateSpectra`, which follows `viewSpectra` unless you define it
  

## v3.0.0 - 2026-11-04

#### Added

- Tracking: every call stores where it came from in the new `origin` column: the queued job class, the Artisan command (`artisan reports:send`) or the route pattern of the HTTP request (`POST /chats/{chat}`, never the URL). A synchronous job run inside a request is named by the job. Turn it off with `tracking.capture_origin` (`SPECTRA_CAPTURE_ORIGIN`)
- Tracking: every call stores its start time to the millisecond in the new `started_at` column (`created_at` is stored to the second). OpenTelemetry spans start at it, and never end before it
- Tracking: an async job that is polled again keeps the origin and start time of the call that started it
- Dashboard: a Traces screen lists one row per trace (origin, calls, failures, models, trackable, duration, cost) with totals for the filtered traces. It has the same filters as the requests list; a trace stays when one of its calls matches, with all its calls in its totals
- Dashboard: a trace page shows a trace's calls on one millisecond timeline, with a lane per origin, cost per model, tags and trackable. The request page's Trace card links to it
- Dashboard: a Conversations screen lists one row per `conversation_id` (turns, failures, models, trackable, cost, last activity) with totals for the filtered conversations. A conversation page shows it as a transcript: each turn's user message and reply, its calls, its cost and the cost so far. Calls with the same `conversation_turn` are one turn
- Dashboard: the requests list filters by `conversation_id`, and the request page links its conversation
- Spans: `Spectra::span($name, $callback, $attributes)` runs the callback as a span of the current trace. AI calls, spans and dispatched jobs inside it become its children; it records its start and end to the millisecond, its attributes, and whether it threw
- Spans: each HTTP request, queued job and Artisan command that makes AI calls gets a root span named by its origin, so a trace is a tree (request, job, call). Units of work without an AI call store nothing. Turn it off with `tracking.root_spans` (`SPECTRA_ROOT_SPANS`)
- Spans: every call stores its own `span_id`. OpenTelemetry exports calls with that id and their real parent, and exports the other spans too. A custom exporter gets them by also implementing `Spectra\Contracts\ExportsSpans`
- Dashboard: the trace page draws the trace as a tree of spans and calls
- Testing: `Spectra::fake()` records spans; `assertSpanRecorded()` and `getSpans()`
- `spectra:prune` deletes spans with the requests
- `SPECTRA_FIRECRAWL_API_KEY`, `SPECTRA_FIRECRAWL_API_URL` and `SPECTRA_FIRECRAWL_TIMEOUT`. The unprefixed `FIRECRAWL_*` names still work
- `SpectraRequest::forTrace()` scope
- Dashboard: the costs screen's top spenders include `trackable_type`, so a user and a team with the same id no longer collide
- OpenAI: GPT-6 Rosalind (`gpt-6-rosalind`, with its long-context price) and GPT-6 Astra for Law (`gpt-6-astra-law`, promotional price through 2026-12-31)
- Google: Gemini Robotics-ER 2 Streaming Preview (`gemini-robotics-er-2-streaming-preview`), $1 / $5 per 1M tokens, doubling on 2027-01-01
- Mistral: Voxtral TTS 3 (`voxtral-mini-tts-3-0`, $13 per 1M characters), Voxtral Mini Transcribe 3 ($0.0035 per minute), Voxtral Mini Transcribe Realtime 3 ($0.008) and Voxtral Small Transcribe 3 ($0.004), with the `-3` and `-latest` ids their model cards list. `voxtral-mini-tts-latest` stays on Voxtral TTS (26.03) until Mistral moves it
- fal.ai: Kling 3.0 Pro image-to-video (`fal-ai/kling-video/v3/pro/image-to-video`), priced like text-to-video ($0.168 per second with audio, $0.112 without)

#### Changed

- Dashboard: the navigation collapses into the menu below 1024px wide (was 640px), so the six screens fit
- Config: built-in providers and pricing classes stay active under a published config, so an older `config/spectra.php` no longer misses providers added since (fal.ai, Scaleway) or prices (ElevenLabs billed $0). Set an entry to `false` to turn a built-in off
- Budgets: the `spectra.budget` middleware takes the provider and model from its arguments, then `budget.default_provider` / `budget.default_model`, and no longer reads them from the request input, which let a client name an allowed model and get past `allowed_models` / `allowed_providers`
- Budgets: `BudgetExceeded` (`wasBlocked: true`) now fires before every hard block, not only cost limits. `limitType` is `{period}_tokens` for token limits, `{period}_requests` for request limits, and `provider` or `model` for allow-list blocks (usage and limit both 0)
- A failed request is any status outside 200-299, or none, everywhere: `SpectraRequest::failed()` / `isFailed()` now include 3xx, like the dashboard and `UsageQueryBuilder::failed()` already did, and so does the exported `is_failed`
- Cost and latency count successful (2xx) requests only, and request counts include failures, everywhere: `UsageQueryBuilder` (`stats()`, `byProvider()`, `byModel()`, `dailyUsage()`, `totalCostCents()`, `averageLatency()`), `HasAiUsageStats` and the dashboard's per-model, per-type, top-spender and trackables lists. A model whose requests all failed now shows with $0
- Usage API: a date-only end (`'2026-11-02'`) now includes that whole day in `between()`, the `getAiUsage*` methods and the `SpectraDailyStat` stats queries
- `trackable_id` and tag ids are strings in the dashboard API, so ULID and UUID ids link to the right trackable
- Pricing: dated ids that only add a date to a model id (`claude-sonnet-4-20250514`) are no longer listed as aliases. They resolve to the same price through date stripping, but `getAliases()` no longer returns them
- Tracking: media downloads time out (30 seconds for images, 60 for videos), and a file that fails is skipped
- Dev-only files (`bin/`, `whisky.json`, `pint.json`, `rector.php`, the PHPStan configs) are no longer in the package download
- `SpectraRequest::$trackable_id` is always a string, also on a row just created from an integer key, the same as a row read back from the database
- Config: a whitespace-only API key in config (`spectra.api_keys.*`, `ai.providers.*.key`) counts as unset, like an empty one

#### Fixed

- OpenAI: 12-hour prompt cache writes (GPT-5.6 and later, Responses API) were billed at the 30-minute rate (1.25x input). They now bill at the 12-hour rate (2.5x input), read from the usage's `input_tokens_details.cache_write_tokens_details.ttl_12h_tokens`, for streamed and non-streamed responses
- Usage API: `UsageQueryBuilder::byProvider()`, `byModel()` and `dailyUsage()`, and the `HasAiUsageStats` methods (`getAiUsageForPeriod()`, `getAiUsageByProvider()`, `getAiUsageByModel()` and the today/week/month shortcuts) always reported `total_tokens` as 0: the sum was read through the model's own `total_tokens` accessor
- Tracking errors no longer reach your code. `Spectra::track()` returns your result when recording fails, a malformed stream chunk is skipped instead of ending your `foreach`, and a provider field of the wrong type drops only that field: the request is still recorded with its cost
- Tracking: a retried persist job no longer saves a duplicate row and counts the spend twice, and a failing stats update, budget report, export or `RequestTracked` listener no longer loses the row. A failed save after the response is reported and no longer stops the app's other terminating callbacks
- Budgets: a database or cache error during the middleware's check is reported and the request goes through, instead of a 500
- Tracking: a usage field of the wrong type (an array, a word) counts as 0 tokens instead of whatever a cast made of it (an array counted as 1)
- Budgets: the spend recorded for a tracked request is rounded up to whole cents like every other budget total, so float noise can no longer add a cent
- OpenTelemetry: exports no longer all fail when `SPECTRA_OTEL_TIMEOUT` is set
- Google: Veo videos tracked over HTTP are billed from the submitted duration and resolution (they were recorded at $0)
- Pricing: a model from a second catalog that shares a provider slug is converted at its own catalog's currency, so a custom USD `scaleway` catalog no longer makes the built-in EUR prices count as USD. Tool-call prices too
- Pricing: an unknown `default_tier` (a typo in `SPECTRA_OPENAI_PRICING_TIER`) logs a warning and is stored as `standard`, the tier it is billed at
- Pricing: a scraped prices entry without a `standard` tier is skipped with a warning instead of replacing the built-in model and billing $0
- `spectra:rebuild-stats` and the scheduled rebuild no longer count the last day twice on SQLite
- Dashboard: "Sort by Usage" works on the requests and trackables screens (it was an SQL error on MySQL and PostgreSQL), and a bad sort direction or page size no longer gives a 500
- Dashboard: searching requests by model works on PostgreSQL (a non-UUID search was an SQL error), and a malformed request id or image index is a 404
- Dashboard: the trackables count is right on MariaDB, and trackable names resolve for apps that use a morph map
- Dashboard: Sora video downloads use the configured OpenAI base URL (Azure and custom base URLs got an error)
- Config: a misspelled watcher class in config is reported and skipped instead of breaking the app at boot
- Migrations: both 2.x migrations are safe to run again on a Spectra database that kept its tables after `migrate:fresh`
- Storage: `store_system_prompts` and `store_tools` set to `false` now keep system prompts and tool definitions out of the database. They were saved anyway inside the stored request body. Spectra now removes `system` / `developer` messages, the `system`, `instructions`, `systemInstruction` and `system_prompt` fields, and the `tools` / `functions` lists before saving

#### Upgrading

- This is a major release (3.0). Follow the [upgrade guide](UPGRADE.md) ([online](https://spectraphp.com/upgrade#from-2x-to-3)); every item below is covered there
- Tracking: run `php artisan spectra:install` to publish and run the new `add_trace_timing_columns_to_spectra_tables` migration. Until you do, Spectra keeps recording calls without the two new columns and logs a warning once per process
- Config: a published `config/spectra.php` gets `tracking.capture_origin` with its default (`true`), so you don't need to publish it again
- Spans: run `php artisan spectra:install` to publish and run the new `add_spans_to_spectra_tables` migration too. Until you do, calls are recorded as before, spans are skipped and a warning is logged once per process. A published config gets `tracking.root_spans` (`true`)
- Spans: an async job polled again keeps the `span_id` and `parent_span_id` of the call that started it
- Config: if you removed a built-in provider or pricing class from your published config to turn it off, set it to `false` instead: built-ins now stay active underneath your config
- Budgets: routes that relied on the `spectra.budget` middleware reading `provider` / `model` from the request input must pass them as arguments: `spectra.budget:openai,gpt-4o`
- `BudgetExceeded` listeners that treat `currentUsage` and `limit` as cents should check `limitType` first: token, request and allow-list blocks now fire it too
- Storage: if you turned off `store_system_prompts` or `store_tools`, rows saved before this release still hold system prompts and tools in their `request` column. Prune or clear them if that matters to you
- `RequestContext`'s list properties (`messages`, `tools`, `requestParameters`, `requestData`, `toolCalls`, `toolCallCounts`, `mediaStoragePath`) are `array` and start as `[]` instead of `null`. Code that checks one with `=== null` should check `=== []` (or `blank()`), and code that assigns `null` should assign `[]`. Passing `null` for one to `new RequestContext([...])` still works and means empty. Empty lists are still stored as NULL
- `SpectraRequest::failed()` now includes 3xx responses, and `UsageQueryBuilder` / `HasAiUsageStats` costs and latencies leave out failed requests, so `->failed()->totalCostCents()` is 0. Recheck reports built on the old numbers

## v2.6.0 - 2026-11-01

#### Added

- Scraped prices: set `SPECTRA_USE_SCRAPED_PRICES=true` and the models in `resources/spectra/scraped-prices.json` (`SPECTRA_SCRAPED_PRICES_PATH`) replace the built-in models with the same id; everything else keeps its built-in price. Off by default, so nothing changes until you turn it on. A missing or broken file logs a warning and falls back to the built-in prices
- `spectra:pricing-scrape` reads the providers' pricing pages with Firecrawl's JSON extraction (`FIRECRAWL_API_KEY`) and saves the prices that differ from the built-in catalog, and new models, to the scraped prices file. Every extracted price must appear next to its model in the page text, and rows with mixed-up columns, impossible prices (cached above input, output below input), outliers or wrong units are skipped and reported. It only scrapes the providers you use: the ones you name, else `SPECTRA_SCRAPE_PROVIDERS`, else the providers Spectra has tracked requests for (`--all` scrapes every provider). `--dry-run` prints the changes only
- `ProviderPricing::sources()`: the pricing pages a catalog is scraped from. Every built-in catalog except OpenRouter lists its pages

#### Upgrading

- Nothing to do. With `use_scraped_prices` off (the default), requests are priced as before, and a published `config/spectra.php` gets the new `costs.use_scraped_prices`, `costs.scraped_prices_path` and `costs.firecrawl` keys with their defaults, so you don't need to publish it again
- Pricing: if one of your pricing classes already has a method called `sources()`, it now overrides `ProviderPricing::sources()`: it must be public and return the list of pricing page URLs (or `[]`)

## v2.5.0 - 2026-10-29

#### Added

- Google: Gemini 3.8 Live, Gemini 3.8 Live Extended Thinking, Gemini 3.1 Flash Live Preview, Gemini 3.5 Live Translate Preview and Gemini Omni Flash (`gemini-omni-1.1-flash`); `gemini-3.1-flash-image-preview` resolves to Gemini 3.1 Flash Image
- Mistral: Z.ai GLM 5.3 Flash and DeepSeek V4.1 Flash (`deepseek-v4-1-flash-1017`); `mistral-medium-2604` resolves to Mistral Medium 3.5
- OpenAI: GPT-6.1 Terra
- Scaleway: `deepseek-v4.1-flash-1017`, the dated id the price list now uses, resolves to DeepSeek V4.1 Flash

#### Fixed

- OpenAI: GPT-5.5 and GPT-5.4 cached input above 272K tokens was billed at the short-context rate (it doubles, like input and output). GPT-5.5 Pro had no long-context price at all ($60 / $270 above 272K)
- Google: Gemini Embedding 2 audio ($6.50) and image ($0.45) input was billed at the text rate ($0.20). Gemini 2.5 Computer Use Preview had no long-context price ($2.50 / $15.00 above 200K)
- Mistral: cached input tokens were billed at the full input price. Every current Mistral model now carries its cached price (10% of input). Mistral Large 4 is $0.70 / $2.10 (its launch sale is over)
- OpenRouter: Gemini cache writes were billed at the input price. They now use OpenRouter's `input_cache_write` rate, the context-cache storage price for the 5-minute TTL

## v2.4.0 - 2026-10-29

#### Added

- fal.ai video prices: Kling 3.0 Pro (`fal-ai/kling-video/v3/pro/text-to-video`), Veo 3.1, Veo 3.1 Fast, Veo 3.1 Lite and Wan 2.2 A14B (`fal-ai/wan/v2.2-a14b/text-to-video`), per second of video. The price follows the request's `resolution` and `generate_audio`, and Wan's `num_frames` is counted at 16 frames per second, as fal bills it. Previously fal.ai videos were recorded at $0
- `ExtractsCostMultiplierForModel` contract: a cost multiplier that depends on the model as well as the request
- `Spectra::propagationHeaders()` and the `spectra.trace` middleware continue a trace and its tags across your own services. The caller sends a W3C `baggage` header with the trace id and its current tags, and the AI calls of the receiving route (and its jobs) join that trace with those tags. Previously a loopback call, such as a tool on your own MCP server, started a new, untagged trace
- Tags: queued jobs inherit the tags of the work that dispatched them: global tags and the `withTags()` tags around the dispatch, down a chain of jobs too. Set `spectra.tracking.propagate_tags` (`SPECTRA_PROPAGATE_TAGS`) to `false` to turn this off
- `Spectra::currentTags()` returns the tags a request tracked right now would get

#### Fixed

- Tracking: a polled async job was measured from its result fetch alone, which has no request body, so anything only the submit request states was lost. A queued fal.ai video had no length and cost nothing. Spectra now remembers the submit request's body with the job's model (in the cache, for a day, without inline `data:` files) and uses it for the result. When request data is stored, the result row keeps that body too, so it shows the prompt

## v2.3.1 - 2026-10-25

#### Fixed

- Apps that opt into immutable dates with `Date::use(CarbonImmutable::class)` crashed on every dashboard request: the package type-hinted `Illuminate\Support\Carbon` but fed it values from `now()` and model datetime casts, which are then `Carbon\CarbonImmutable`. Date parameters, properties and return types now accept any `Carbon\CarbonInterface`. This also fixes OpenTelemetry span export, where the `instanceof` check silently turned every timestamp into `0`
- A subclass that overrides one of these methods with a `Carbon` parameter type (for example `UsageQueryBuilder::between()`) must widen it to `CarbonInterface`

## v2.3.0 - 2026-10-24

#### Added

- Azure OpenAI requests are now tracked as `openai`. The `{resource}.openai.azure.com`, `{resource}.cognitiveservices.azure.com` and `{resource}.services.ai.azure.com` hosts are detected, and Azure paths (`/openai/deployments/{deployment}/...`, `/openai/v1/...`, `/openai/responses`) are mapped to the OpenAI `/v1` endpoints. Previously these requests were skipped without any error
- Azure OpenAI: custom Azure domains are detected through `spectra.endpoint_urls.azure` or laravel-ai's `ai.providers.azure.url` (`AZURE_OPENAI_URL`), without replacing the OpenAI base URL
- `Provider::normalizeEndpoint()` lets a provider map another path layout onto its endpoints before matching

## v2.2.0 - 2026-10-21

#### Added

- `Spectra::withTags($tags, $callback)` tags only the requests sent while the callback runs, including the requests Spectra tracks by itself. Calls nest, and the outer tags come back when a call ends, even if it throws. One request or job can now tag each of its AI calls on its own

#### Fixed

- `SpectraFake::startRequest()` ignored global tags, and a request's own metadata replaced the global metadata instead of being merged with it

## v2.1.0 - 2026-10-20

#### Added

- OpenRouter embeddings (`/api/v1/embeddings`) and reranking (`/api/v1/rerank`) are now tracked. Previously these requests matched no handler and were recorded without tokens or cost. Embeddings record input tokens; reranking records search units and, when reported, tokens. Both take their cost from OpenRouter's reported `usage.cost`, including the upstream cost for BYOK, like chat requests

## v2.0.1 - 2026-10-19

#### Fixed

- Migrations failed with "relation already exists" when Spectra used a dedicated `spectra.storage.connection`: the app's `migrate:fresh` only drops tables on the default connection, so the Spectra tables survived while the migrations showed as pending. Both migrations now skip tables and columns that already exist

## v2.0.0 - 2026-10-15

Spectra 2.0 fixes how requests are tracked and priced, updates every pricing
catalog, and ships a redesigned dashboard. See [UPGRADE.md](UPGRADE.md).

#### Tracking fixes

- Streaming through Laravel's HTTP client no longer breaks the app: 1.x read the whole stream before the app could, which left the app with an empty body and stored a zero-token row. Streams are now tracked automatically as the app reads them (HTTP client, Prism, Laravel AI SDK, openai-php, Guzzle stacks), including SSE, newline-delimited JSON and streamed JSON arrays, streams the app stops reading early, and error events sent inside a stream
- Anthropic prompt caching was billed far too low: cache reads were subtracted from `input_tokens` (which already excludes them) and cache writes were never billed. Prompt tokens now include cache reads and writes, and 5-minute and 1-hour writes bill at their own rates
- Gemini thinking tokens and tool-use prompt tokens, and xAI reasoning tokens, are now billed
- The pricing tier the provider reports (batch, flex, priority/fast, ultrafast) now wins over the request's own tier, so downgraded or project-default tiers are priced right
- A finished Replicate prediction threw an exception into the app's own `Http::post()` call (ISO timestamps were subtracted as numbers)
- Polled async jobs (video, background responses, predictions, queued jobs) were counted once per poll in daily stats and budgets; repeat writes now add only what changed
- OpenAI Responses latency was replaced by whole-second provider timestamps
- Trackables were stored with the class name but looked up by morph alias, so budgets and per-user usage found nothing in apps with a morph map
- An explicit trackable was replaced by the signed-in user
- Global tags, trackable, pricing tier and metadata leaked between queued jobs and Octane requests (`Spectra` is now a scoped service)
- Saving a tracked request could throw into the app (e.g. a duplicate daily-stat row under load); failures are now reported instead
- With prompt storage turned off, the raw request body was still saved
- Budget alerts fired on every PHP-FPM request after a threshold, but never again in long-running workers; they now fire once per period, using the cache
- Multipart requests (audio uploads) lost their model when the file came first, which priced them at $0
- Provider error responses are stored with the provider's message; connection failures are recorded and still thrown

#### Pricing

- New pricing dimensions: cache writes, long-context prices (`aboveInputTokens`), prices that change on a date (`since`), audio and image token rates, `fast` and `ultrafast` tiers, `megapixel`, `page` and `request` units, model aliases, retired models, per-catalog currency with exchange rates, provider-reported costs, and regional surcharges
- All 12 catalogs updated to current models and prices (October 2026), including Claude 5.x, GPT-6 / GPT-5.6, Gemini 3.8 / 4, Grok 4.5–4.7, and many corrections; retired models are kept for history and marked
- Model ids resolve through aliases, dated snapshots and routing suffixes, and the model the provider served is priced first

#### Requirements

- Laravel 12 or 13 (Laravel 11 support is dropped; it no longer receives security fixes). PHP 8.2–8.5. The test suite runs on Pest 3, 4 or 5.

#### Added

- One trace per request: all AI calls of the same HTTP request, queued job or Artisan command share a trace id, queued jobs dispatched during a request keep it, and an incoming W3C `traceparent` header is joined (its span becomes the OpenTelemetry parent). New `Spectra::currentTraceId()` and `Spectra::newTrace()`, and `tracking.trace_per_request` / `tracking.use_traceparent` config
- New columns: `cached_tokens`, `cache_write_tokens`, `page_count`, `currency`, `error_type`, `error_message`, `parent_span_id`, `conversation_id`, `conversation_turn`, `request_source`, `laravel_request_id`, `ip_address`, `user_agent` (and matching daily-stat totals)
- `spectra.costs.exchange_rates` config
- `spectra:prune --stats-days`; prune now deletes stored media and works in chunks
- OpenTelemetry spans follow the current GenAI semantic conventions (cache read/write, reasoning, stream, conversation and error attributes)
- Workbench demo data (`vendor/bin/testbench workbench:build`) for working on the dashboard

#### Dashboard

- Redesigned UI: crisper neutral palette, refined typography with tabular numbers, a cleaner header and navigation, sparklines, breakdown legends with amounts and shares, a colour-blind-safe chart palette that follows the light/dark theme, and a new request detail page with the input (uncached, cache read, cache write) and output (answer, reasoning) token breakdown, error details and request origin, and a Trace card that shows every AI call of the same request as a timeline with its total cost, tokens and time

## v1.3.0 - 2026-07-04

#### Added

- Cohere embed and rerank handlers (`/v1` + `/v2` endpoints, billed via `meta.billed_units`) — embed/rerank requests were previously tracked with zero metrics and $0 cost
- Groq Whisper transcription handler (per-minute billing from the `verbose_json` duration)
- Mistral Voxtral audio handlers: transcription (per-minute via `usage.prompt_audio_seconds`) and TTS (per-character, with base64 `audio_data` media persistence)
- `ElevenLabsPricing` catalog (per-character rates from the published API pricing) — ElevenLabs TTS previously recorded $0; Ollama's deliberate $0 is now documented in the pricing docs
- `SearchMetrics` and a `searchCount` on the request context, so per-search models bill the actual number of billed search units (and never bill failed requests)
- Post-persist budget reporting: `BudgetExceeded` (with `wasBlocked = false`) now fires when the request that actually crosses a cost limit is recorded — pre-flight middleware can only see spend from previous requests (documented in the budgets guide)
- `spectra.storage.store_request_data` config key to control storage of raw API request parameters independently of `store_prompts` (defaults to following `store_prompts`)
- `PricingTier::Hd` for DALL·E 3 HD and Sora Pro — explicit `'hd'` tier requests previously fell back to standard pricing silently
- `total_reasoning_tokens` in `SpectraDailyStat::getAggregatedStats()`
- fal.ai and Scaleway provider logos in the dashboard
- Provider tracking tests for OpenRouter, Ollama, and Scaleway; endpoint tests for the media, config, and detail controllers; `EnforceBudgetLimit` middleware tests; characterization tests locking the dashboard endpoint numbers

#### Fixed

- OpenRouter image-generation responses were processed by the chat handler (wrong registration order), losing image counts, media persistence, and per-image cost
- Dashboard cost and latency aggregates were inconsistent: nine queries (overview stats, model-type breakdowns, top models, and the trackable stats/usage/latency endpoints) included failed requests in cost and latency sums while the rest excluded them — cost and latency now aggregate over successful (2xx) requests everywhere, while request counts still include failures
- `Spectra::costs()->monthly()` crashed on SQLite (`EXTRACT()` is not supported) — replaced with a driver-aware period expression covering SQLite, MySQL, and PostgreSQL
- Fractional-cent costs were truncated to integers in `UsageQueryBuilder::stats()`, `totalCostCents()`, and the `HasAiUsageStats` trait (`UsageStats::$totalCostInCents` is now a float)
- 3xx responses were counted in `request_count` but excluded from both `successful_count` and `failed_count`, breaking `success + failed = total`; anything outside 2xx now counts as failed
- Costs-by-user grouped by `trackable_id` alone, merging different polymorphic types that share an id; it now groups by type + id and resolves a `user_name` for the dashboard
- A stream that failed before its first chunk leaked its pending Guzzle context to the next stream, which inherited the wrong provider/model; empty streams no longer persist all-zero request rows
- Budget sums could exceed a limit through float noise alone — sums are rounded to storage precision before the conservative ceil
- Video downloads always sent `Content-Type: video/mp4`; the real stored extension (webm/mov/avi) is now used for the mime type and filename
- `spectra:rebuild-stats` silently did nothing when `--from` was after `--to` (now errors), and gained the missing `#[AsCommand]` attribute
- A typo'd `SPECTRA_DASHBOARD_LAYOUT` silently disabled stat filtering; unknown layouts now log a warning
- OpenAI Responses API image handler checked `prompt_tokens_details` before `input_tokens_details` for cached tokens
- Missing `dist/` assets now log an actionable warning instead of rendering a blank, unstyled dashboard; removed favicon references to files that don't ship

#### Changed

- Removed all 21 `src/Queries/` classes — dashboard aggregates now compose an internal `Support\Query\RequestAggregateQuery` fluent builder that owns the shared scaffolding (date ranges, success filtering, layout/trackable scoping, aggregate select bundles); the cost select alias is standardized to `cost`
- `SpectraRequest` now hides the raw `request`/`response` payloads from serialization by default — the requests list endpoint ships lightweight rows, and the detail endpoint re-exposes them explicitly
- The requests-list search matches model names and exact ids (request id, response id, trace id) instead of running unindexable `LIKE` scans over the full response payload
- Streaming detection is shared via `Support\Tracking\StreamDetector` instead of duplicated across the Guzzle middleware and the Http macro
- `ModelDefinition::pricingUnit()` accepts a `PricingUnit` enum or string and validates it
- `HasAiBudget::getBudgetStatus()` defaults to the configured budget provider/model instead of a hardcoded `gpt-4`
- Migrations are published via `publishesMigrations()`; `per_page` is clamped to 100; `composer analyse` sets a 1G memory limit
- Documentation drift fixed: pricing map (fal.ai, Scaleway, ElevenLabs), budget defaults, new storage key, and budget pre-flight semantics

## v1.2.0 - 2026-06-28

#### Added

- `Spectra::forUser()` now accepts an integer user ID and loads the configured auth user model (`config('auth.providers.users.model')`) automatically, in addition to a `Model` instance
- Date-suffix tolerant pricing lookups — an undated catalog entry (e.g. `claude-opus-4-8`) now matches the dated snapshot id the API returns (e.g. `claude-opus-4-8-20260528`), and OpenAI-style `gpt-4o-2024-08-06` resolves to `gpt-4o`
- `search` pricing unit and `CostCalculator::calculateBySearches()` for per-search billed models (e.g. Cohere Rerank)
- New built-in models: Anthropic (Opus 4.8/4.7, Sonnet 4.6, Fable 5, Mythos 5), OpenAI (GPT-5.5, GPT-5.5 Pro, GPT-5.4 / mini / nano / pro), Google (Gemini 3.5 Flash, 3.1 Pro, 3.1 Flash-Lite, Embedding 2, 3.1 Flash TTS/Image, Veo 3.1 preview), xAI (Grok 4.3, Grok 4.20 variants, Grok Build 0.1), Mistral (Devstral 2, Mixtral 8x7B/8x22B, NeMo, Moderation, Voxtral TTS/Transcribe)
- Facade `@method` annotations for the `SpectraFake` testing helpers (`assertTracked`, `assertRequestCount`, …)
- `PricingCatalogInvariantsTest` and per-unit cost tests guarding against models that silently bill 0
- `declare(strict_types=1)` across the codebase, enforced via a `declare_strict_types` Pint rule

#### Fixed

- Cohere `rerank-v3.5` (and any `search`-unit model) silently billed $0 because the pricing unit was unsupported and fell through to the token path
- Cost was calculated twice — `RequestContext` produced a token-only cost that `RequestPersister` silently overwrote. Both now share a single `RequestCostCalculator`, so the in-memory cost is unit-aware and matches the persisted value
- Corrected stale Mistral prices (Medium 3.5, Small 4, and `mistral-embed` which was priced 10× too low)
- `PruneCommand::handle()` now returns an exit code

#### Changed

- Refreshed the built-in pricing catalog to current provider rates (Anthropic, OpenAI, Google, xAI, Mistral)
- Collapsed duplicated provider handler logic into a shared `OpenAiCompatibleChatHandler` base class and an `ExtractsModelField` trait
- `composer analyse` now analyses `src` only (matching CI) instead of erroring on test-only static-analysis false positives
- Removed the dead `Provider::isStreamingResponse()` method and the unused empty `resources/pricing` directory
- Documented a "Keeping Prices Current" workflow (per-provider source URLs + last-reviewed date) in the pricing docs

## v1.1.0 - 2026-06-05

#### Fixed

- Widen `trackable_id` from UUID to string on `spectra_requests` and `spectra_daily_stats` so trackable models can use UUIDs, ULIDs, or integer primary keys (a new follow-up migration handles the schema change)
- Remove `formatted_expires_at` from `SpectraRequest::$appends` and append it explicitly in `GetRequestDetails`, preventing `MissingAttributeException` on partial-select endpoints when the consuming app enables strict-mode models

## v1.0.0

#### Added

- Add support for [Scaleway](https://www.scaleway.com) provider (Generative APIs: chat, embeddings, and Whisper transcription)

## v1.0.0-beta.1 - 2026-06-03

#### Added

- Add support for Laravel 13

## v0.2.0 - 2026-01-26

#### Breaking Changes

- Extract `extractModelFromResponse()` from `Handler` contract into a new `ExtractsModelFromResponse` interface. Custom handlers that implement this method must now implement `ExtractsModelFromResponse` separately.

#### Added

- Add support for [fal.ai](https://fal.ai) provider (image generation)
- Add `ExtractsModelFromResponse` contract for handlers that extract model names from response payloads

#### Changed

- Make GPT-5.2 the default model in `budget` instead of GPT-4
- Update `custom-providers.md` documentation

## v0.1.0 - 2026-01-16

- Initial release

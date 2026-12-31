---
paths:
  - 'src/Models/**'
  - 'src/Support/Query/**'
  - 'src/Support/Concerns/**'
  - 'database/factories/**'
---

# Models and queries

## Spectra's models live on Spectra's connection
`SpectraRequest`, `SpectraBudget`, `SpectraTag` and `SpectraDailyStat` read their connection from `config('spectra.storage.connection')` and their tables start with `spectra_`. Keep that for every new model. Ids are UUIDs (`HasUuids`); trackable and budgetable ids are strings, because users' models may use UUID, ULID or integer keys.

## Keep the @property docblock in step with the migrations
Each model lists every column as `@property`, and every accessor and `withCount()` alias as `@property-read`. When a migration adds a column, add it here in the same change, so PHPStan stays clean.

## Cast every typed column
A model guards its id and nothing else: `#[Guarded(['id'])]` (`SpectraRequestPayload`, keyed by `request_id`, has no id and is `#[Unguarded]`). Laravel checks a guarded list against the table's columns, which costs a query per model in every process and drops a key that isn't a column, so the package's own tracking writes skip the check: `forceFill()` and `forceCreate()` in `RequestWriter`, `RequestPersister`, `SpanWriter`, `ScoreRecorder`, `SpectraDailyStat::record()` and the fakes, which also set the id a call was given before it was stored. A write fed by request input (the dataset, dashboard and budget controllers) uses `create()` or `fill()`, so the guard applies. The test base class turns on `Model::preventSilentlyDiscardingAttributes()`: a write the guard would drop fails a test.

Declare casts in `casts()`: `integer`, `boolean`, `array` (never its undocumented alias `json`), `datetime`. Type-hint dates as `CarbonInterface`, never `Illuminate\Support\Carbon`: apps may switch to `CarbonImmutable` with `Date::use()` (`ImmutableDatesTest`). Use the package's existing style, with Laravel 13's attributes on the class: `#[Guarded(['id'])]` (`SpectraTag` keeps `#[Fillable(['name'])]`, so tags can only be created by name), `#[WithoutTimestamps]`, `#[Hidden]`, `#[Appends]`, and no `#[Table]`: name the model so Laravel's inferred table is the `spectra_` one (`SpectraRequest` → `spectra_requests`). Scopes are `#[Scope]` methods, except a filter named after a column (`provider()`, `model()`), which is a method of `ProviderModelBuilder` (see `src.md`).

## Accessors derive; they don't query
Write accessors and mutators as `protected function name(): Attribute`, never `getNameAttribute()` / `setNameAttribute()`. They only derive a value from the model's own columns: no queries. The one exception is `SpectraRequest`'s `request` and `response`, read from `spectra_request_payloads` on first use so every reader keeps working; list queries never ask for them, and code reading many calls' bodies loads them first with `PayloadStore::loadInto()`.

## Models hold data, not workflows
No tracking, pricing or budget logic in a model; those belong in `Support/`. `SpectraDailyStat`'s public static `record()`, `accumulate()` and aggregate readers predate this and are public API; don't add more. Expose state questions as predicates. Keep `request` and `response` in `#[Hidden]` on `SpectraRequest`, so list queries and integrations stay light.

## Write SQL every driver runs
Users run SQLite, MySQL, MariaDB and PostgreSQL. Prefer the query builder; when raw SQL is needed, branch on the driver (`CostQueryBuilder::monthlyPeriodExpression()` uses `strftime` / `TO_CHAR` / `DATE_FORMAT`). Never use `EXTRACT()`, `ILIKE`, JSON operators or `::` casts without a per-driver branch. Compare dates with `whereDate()`: SQLite stores date casts as `Y-m-d 00:00:00`.

## Where queries live
One filter on one model is a scope; the `provider()` and `model()` filters that `SpectraRequest` and `SpectraDailyStat` share live in `Support/Query/ProviderModelBuilder`. Dashboard aggregates go through `Support/Query/RequestAggregateQuery`. `CostQueryBuilder` and `UsageQueryBuilder` back the public `Spectra::costs()` / `Spectra::usage()` API, so their method names are public API. No repositories.

## An aggregate alias never shares a name with an accessor
Reading an alias through a model runs the accessor of the same name instead: `SUM(prompt_tokens + completion_tokens) as total_tokens` on `SpectraRequest` runs its `totalTokens()` accessor, which adds two columns the query never selected and returns 0. Name aliases for what they sum (`tokens_sum`, as `RequestAggregateQuery`, `UsageQueryBuilder` and `HasAiUsageStats` do), and map them to the public key (`total_tokens`) when you build the result. Aggregating on `toBase()` avoids accessors too.

## Filter and aggregate in the database
Never `->get()` a table and filter in PHP. Select only the columns you read, aggregate in SQL, use `pluck()` for lists, and delete or update large sets in chunks (`spectra:prune` deletes in batches so a big table is not locked by one query).

## Assume the host app is strict
A host app may turn on `Model::shouldBeStrict()`. Eager-load every relation you read, select every column you later read, and never rely on lazy loading.

## Polymorphic columns store the morph class
`trackable_type` and `budgetable_type` store `$model->getMorphClass()`, so users' morph maps work. Never write `::class` there directly.

# Judges

You can't read every answer your AI gives, and few users click a thumb. A judge reads a share of them for you: a second, usually cheaper, model that is asked one question about each answer, such as "does this reply answer the question?", and saves what it says as a [score](/scores).

<a name="what-is-a-judge"></a>
## What Is a Judge?

A judge is a model you ask to grade the answers of another model. You write the question; the judge gives a score and a short reason for it. When a customer asks "where is my order?" and your support assistant replies "please check our website", the judge that looks for helpful answers says *no: the reply doesn't say where the order is*.

A judge works on real traffic, after the answer was sent, so your users never wait for it. That makes it different from:

- An [evaluation](/evaluations), which runs your code over a fixed list of examples before you ship a change.
- An [annotation queue](/annotations), where a person does the reading. A judge is quicker and cheaper but makes mistakes, so let a person check some of the same answers now and then.

Its scores show wherever scores do: on the call, its trace and its conversation, in the Overview's totals, and on the [Prompts](/prompts) screen when you compare prompt versions. An [alert](/alerts) can tell you when they drop.

::: warning What it sends and what it costs
A judge sends the user's message and the reply to the provider you name, which may not be the one that wrote the reply. Every grade is a paid call. No judge runs until you add one.
:::

<a name="adding-a-judge"></a>
## Adding a Judge

Add judges to `config/spectra.php` under `judges`, each with a name of your choice:

```php
'judges' => [
    'support-quality' => [
        'provider' => 'openai',
        'model' => 'gpt-5.4-mini',
        'question' => 'Does the reply answer the question, politely and without vague advice?',
        'score' => ['name' => 'helpful', 'type' => 'boolean'],
        'sample' => 0.05,
        'filter' => ['prompt_name' => 'support-answer'],
        'daily_limit' => 100,
    ],
],
```

This judge reads one in twenty of the traces that used the `support-answer` prompt, says whether each answer was helpful, and spends at most about $1 a day.

| Key | Default | |
| --- | --- | --- |
| `provider` | | Where the judge's model runs: `openai`, `anthropic`, `google`, `groq`, `mistral`, `openrouter`, `xai`, `cohere` or `ollama`. It uses the [API key](/configuration#api-keys) Spectra finds for that provider. |
| `model` | | The provider's id of the model. It needs a [price](/pricing), or the daily limit couldn't work. Models at OpenRouter and Ollama don't. |
| `question` | | What the judge answers about each reply. |
| `score` | | The score it gives: a `name` and a `type`, see below. |
| `sample` | `0` | The share of traces it grades, from `0` to `1`: `0.05` is one trace in twenty. With `0` it grades only when you run [`spectra:judge`](#trying-a-judge). |
| `filter` | all calls | Which calls it grades. The keys are those of a [review queue](/annotations#filling-a-queue), without `failed`. |
| `daily_limit` | `100` | The most it may spend in a day, in cents. |

A typo in a judge never stops your calls from being recorded. The error goes to your exception handler, and the dashboard shows it.

<a name="score-types"></a>
### Score Types

```php
'score' => ['name' => 'helpful', 'type' => 'boolean'],
'score' => ['name' => 'accuracy', 'type' => 'numeric', 'min' => 1, 'max' => 5],
'score' => ['name' => 'issue', 'type' => 'categorical', 'options' => ['wrong-facts', 'tone', 'none']],
```

Yes or no is the most reliable: models are better at answering a clear question than at telling a 3 from a 4. To look at several things, add a judge for each. An answer outside the range or the options is not saved.

<a name="trying-a-judge"></a>
## Trying a Judge

Try the question on answers you already have before the judge grades live ones. Leave `sample` at `0` and run:

```shell
php artisan spectra:judge support-quality --limit=10 --preview
```

It prints the grade, the reason and the cost of the ten newest answers that match the filter. `--preview` saves no scores, but the calls are real: you pay for them, and they count towards the daily limit. Read the reasons, and reword the question until you agree with them. Then set `sample`.

Without `--preview` the scores are saved, so the same command grades answers from before you added the judge. An answer the judge already graded is left out.

<a name="what-is-graded"></a>
## What Is Graded

A judge grades one call at a time: the last message the user wrote, and the model's reply. It doesn't see the system prompt or the rest of the conversation, so ask something that can be answered from those two.

It reads them as Spectra stored them. Text [redaction](/configuration#redaction) masked stays masked, and a very long message or reply is cut at 40,000 characters. These calls are skipped, and cost nothing:

- Failed calls, and calls that are not text, such as embeddings and images.
- Calls without a stored message or reply, because `store_prompts` or `store_responses` is off or [payload sampling](/configuration#sampling) left them out.
- Calls that ended with the model asking for a [tool](/tools). The answer that follows is graded.
- Calls tagged `judge`, `eval` or `playground`: a judge's own, an evaluation's and the [Playground's](/playground).

<a name="costs"></a>
## What It Costs {#costs}

A judge's calls are recorded like any other, so they show in your costs. Each is a trace of its own, tagged `judge`, under the prompt name `judge:` and the judge's name. It has no user, so it never counts towards anyone's [budget](/budgets), and it isn't sampled into review queues. The version is worked out from the question, so the Prompts screen compares the wordings you tried.

Once a judge has spent its `daily_limit`, it stops until midnight in your app's timezone. The calls it skipped are not graded later; run `spectra:judge` for those. Several queue workers grading at once can go over the limit by the few calls they had already started.

<a name="queue"></a>
## The Queue {#queue}

Each grade is a queued job on the connection and queue in [`spectra.queue`](/configuration#queue), also when `spectra.queue.enabled` is off. So you need a [queue worker](https://laravel.com/docs/queues#running-the-queue-worker). With the `sync` connection there is none: the answer is graded after the response is sent, which keeps that PHP process busy until the judge answers.

When the provider is down or limits your rate, the job is tried again after 30 seconds and after 5 minutes, then fails like any other job. A wrong key or an unknown model is not tried again: Spectra logs a warning, at most once an hour.

<a name="dashboard"></a>
## On the Dashboard {#dashboard}

The Evals screen lists each judge with its model, question and filter, how many calls it made today, what it spent of its limit, and why it isn't grading, if it isn't. Judges are changed in the config, not on the dashboard.

Each grade shows on the page of the call it belongs to, with the judge's reason as the comment. The score's metadata holds the judge's name (`judge`), its model (`model`) and the id of the judge's own call (`judge_request`).

<a name="alerts"></a>
## Alerting on a Drop {#alerts}

An alert rule can watch the average of a score. For a yes or no score, that is the share of yes:

```php
'alerts' => [
    'rules' => [
        ['name' => 'Answers got worse', 'metric' => 'score', 'score' => 'helpful', 'below' => 0.8, 'window' => 1440],
    ],
],
```

See [Alerts](/alerts#score-rules).

<a name="your-own-judge"></a>
## Writing Your Own {#your-own-judge}

When a judge needs more than the message and the reply, such as the documents the answer was based on, write it yourself: send your own prompt from a queued job, and save the result with [`Spectra::score()`](/scores#scoring-one-call).

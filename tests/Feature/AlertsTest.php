<?php

declare(strict_types=1);

/**
 * Alerts: rules from spectra.alerts.rules checked by spectra:check-alerts.
 * A broken rule fires once, again after its cooldown, and resolves when it
 * recovers, notifying email, Slack and a webhook; the dashboard shows each
 * rule's value now.
 */

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Spectra\Enums\AlertMetric;
use Spectra\Enums\ScoreType;
use Spectra\Events\AlertResolved;
use Spectra\Events\AlertTriggered;
use Spectra\Http\Controllers\Api\AlertsController;
use Spectra\Mail\AlertMail;
use Spectra\Models\SpectraRequest;
use Spectra\Models\SpectraScore;
use Spectra\Support\Alerts\AlertRule;

beforeEach(function (): void {
    $this->freezeTime();
    Http::fake();
    Mail::fake();
    Event::fake([AlertTriggered::class, AlertResolved::class]);

    config()->set('spectra.alerts.rules', [
        ['name' => 'High error rate', 'metric' => 'error_rate', 'above' => 0.2, 'window' => 15, 'min_requests' => 5],
    ]);
    config()->set('spectra.alerts.cooldown', 60);
    config()->set('spectra.alerts.notify', [
        'mail' => 'ops@example.com, cto@example.com',
        'slack_webhook_url' => 'https://hooks.slack.test/T1',
        'webhook_url' => 'https://alerts.example.test/spectra',
    ]);
});

/**
 * Store calls made in the last few minutes, the given number of them failed.
 */
function recentCalls(int $succeeded, int $failed, array $attributes = []): void
{
    SpectraRequest::factory()->count($succeeded)->create(['status_code' => 200, 'created_at' => now()->subMinutes(2), ...$attributes]);
    SpectraRequest::factory()->count($failed)->create(['status_code' => 500, 'created_at' => now()->subMinutes(2), ...$attributes]);
}

/**
 * Store yes or no scores given in the last few minutes, or at the given time.
 *
 * @param  list<bool>  $values
 */
function recentScores(string $name, array $values, ?CarbonInterface $at = null): void
{
    foreach ($values as $value) {
        SpectraScore::factory()->create(['name' => $name, 'type' => ScoreType::Boolean, 'value' => $value ? 1 : 0, 'created_at' => $at ?? now()->subMinutes(2)]);
    }
}

it('notifies mail, Slack and the webhook when a rule fires', function (): void {
    recentCalls(succeeded: 6, failed: 4);

    $this->artisan('spectra:check-alerts')->expectsOutputToContain('FIRING')->assertSuccessful();

    Event::assertDispatched(fn (AlertTriggered $event): bool => $event->value === 0.4);
    Mail::assertSent(AlertMail::class, fn (AlertMail $mail): bool => $mail->hasTo('ops@example.com') && $mail->hasTo('cto@example.com') && ! $mail->resolved);
    Http::assertSentCount(2);
    Http::assertSent(fn ($request): bool => $request->url() === 'https://hooks.slack.test/T1' && Str::contains($request['text'], 'High error rate: 40%'));
    Http::assertSent(fn ($request): bool => $request->url() === 'https://alerts.example.test/spectra' && $request['status'] === 'firing' && $request['value'] === 0.4);
});

it('links an alert to the dashboard', function (): void {
    recentCalls(succeeded: 6, failed: 4);

    $this->artisan('spectra:check-alerts')->assertSuccessful();

    Http::assertSent(fn ($request): bool => $request->url() === 'https://alerts.example.test/spectra' && $request['dashboard_url'] === route('spectra.dashboard'));
});

it('stays quiet when a firing rule is checked again within the cooldown', function (): void {
    recentCalls(succeeded: 6, failed: 4);
    $this->artisan('spectra:check-alerts');
    $this->travel(10)->minutes();

    $this->artisan('spectra:check-alerts')->assertSuccessful();

    // Still the first check's one event and two HTTP notifications.
    Event::assertDispatchedTimes(AlertTriggered::class, 1);
    Http::assertSentCount(2);
});

it('notifies again after the cooldown while the rule keeps firing', function (): void {
    recentCalls(succeeded: 6, failed: 4);
    $this->artisan('spectra:check-alerts');

    $this->travel(61)->minutes();
    recentCalls(succeeded: 1, failed: 5);
    $this->artisan('spectra:check-alerts');

    Event::assertDispatchedTimes(AlertTriggered::class, 2);
});

it('resolves once the rule recovers', function (): void {
    recentCalls(succeeded: 6, failed: 4);
    $this->artisan('spectra:check-alerts');

    $this->travel(20)->minutes();
    recentCalls(succeeded: 10, failed: 0);
    $this->artisan('spectra:check-alerts')->expectsOutputToContain('ok');

    Event::assertDispatched(fn (AlertResolved $event): bool => $event->value === 0.0);
    Http::assertSent(fn ($request): bool => $request->url() === 'https://alerts.example.test/spectra' && $request['status'] === 'resolved');
});

it('does not judge a rate below min_requests calls', function (): void {
    recentCalls(succeeded: 1, failed: 2);
    config()->set('spectra.alerts.rules', [
        ['name' => 'Errors', 'metric' => 'error_rate', 'above' => 0.2, 'min_requests' => 5],
    ]);

    $this->artisan('spectra:check-alerts')->assertSuccessful();

    Event::assertNotDispatched(AlertTriggered::class);
});

it("counts only the calls of the rule's provider", function (): void {
    recentCalls(succeeded: 5, failed: 0, attributes: ['provider' => 'openai']);
    recentCalls(succeeded: 0, failed: 9, attributes: ['provider' => 'anthropic']);
    config()->set('spectra.alerts.rules', [
        ['name' => 'OpenAI errors', 'metric' => 'error_rate', 'above' => 0.2, 'provider' => 'openai', 'min_requests' => 5],
    ]);

    $this->artisan('spectra:check-alerts')->assertSuccessful();

    Event::assertNotDispatched(AlertTriggered::class);
});

it('fires on the nearest-rank p95 latency', function (): void {
    foreach ([100, 200, 300, 400, 5000] as $latency) {
        SpectraRequest::factory()->create(['status_code' => 200, 'latency_ms' => $latency, 'created_at' => now()->subMinute()]);
    }
    config()->set('spectra.alerts.rules', [
        ['name' => 'Slow', 'metric' => 'latency_p95', 'above' => 1000, 'min_requests' => 5],
    ]);

    $this->artisan('spectra:check-alerts')->assertSuccessful();

    // p95 of five calls is the fifth (nearest rank).
    Event::assertDispatched(fn (AlertTriggered $event): bool => $event->rule->name === 'Slow' && $event->value === 5000.0);
});

it('keeps a below-spend rule quiet while spend is above it', function (): void {
    SpectraRequest::factory()->count(5)->create(['status_code' => 200, 'total_cost_in_cents' => 30, 'created_at' => now()->subMinute()]);
    config()->set('spectra.alerts.rules', [
        ['name' => 'Spend', 'metric' => 'cost', 'below' => 100],
    ]);

    $this->artisan('spectra:check-alerts')->assertSuccessful();

    // 5 × 30 = 150 cents, not below 100.
    Event::assertNotDispatched(AlertTriggered::class);
});

it('shows spend in the currency symbol of the config', function (): void {
    config(['spectra.costs.currency_symbol' => '€']);

    expect(AlertMetric::Cost->format(12345))->toBe('€123.45');
});

describe('a score rule', function (): void {
    beforeEach(function (): void {
        config()->set('spectra.alerts.rules', [
            ['name' => 'Answers got worse', 'metric' => 'score', 'score' => 'helpful', 'below' => 0.8, 'window' => 60, 'min_requests' => 4],
        ]);
    });

    it('fires when the average of the score falls below its threshold', function (): void {
        recentScores('helpful', [true, true, true, false]);
        recentScores('polite', [false, false, false, false]);
        recentScores('helpful', [true, true, true, true], now()->subHours(2));

        $this->artisan('spectra:check-alerts')->expectsOutputToContain('FIRING')->assertSuccessful();

        Event::assertDispatched(fn (AlertTriggered $event): bool => $event->value === 0.75);
        Http::assertSent(fn ($request): bool => $request->url() === 'https://hooks.slack.test/T1' && Str::contains($request['text'], 'Average score [helpful] below 0.8 over 1 hour'));
    });

    it('stays quiet below min_requests scores', function (): void {
        recentScores('helpful', [false, false, false]);

        $this->artisan('spectra:check-alerts')->assertSuccessful();

        Event::assertNotDispatched(AlertTriggered::class);
    });
});

it('rejects a rule it cannot check', function (array $rule, string $message): void {
    expect(fn (): AlertRule => AlertRule::fromConfig($rule))->toThrow(InvalidArgumentException::class, $message);
})->with([
    'no name' => [['metric' => 'cost', 'above' => 1], 'needs a name'],
    'unknown metric' => [['name' => 'x', 'metric' => 'tokens', 'above' => 1], 'unknown metric'],
    'no threshold' => [['name' => 'x', 'metric' => 'cost'], 'either `above` or `below`'],
    'score metric without a score' => [['name' => 'x', 'metric' => 'score', 'below' => 0.8], 'needs a `score`'],
    'score on another metric' => [['name' => 'x', 'metric' => 'cost', 'above' => 1, 'score' => 'helpful'], 'only the score metric'],
    'score of one provider' => [['name' => 'x', 'metric' => 'score', 'score' => 'helpful', 'below' => 0.8, 'provider' => 'openai'], "can't be narrowed"],
    'both thresholds' => [['name' => 'x', 'metric' => 'cost', 'above' => 1, 'below' => 2], 'either `above` or `below`'],
]);

it("shows each rule's value and state on the dashboard", function (): void {
    recentCalls(succeeded: 6, failed: 4);
    $this->artisan('spectra:check-alerts');

    $alerts = app()->call([resolve(AlertsController::class), '__invoke'])->toArray();

    expect($alerts['error'])->toBeNull()
        ->and($alerts['alerts'][0]->toArray())->toMatchArray([
            'name' => 'High error rate',
            'rule' => 'Error rate above 20% over 15 minutes',
            'value' => '40%',
            'firing' => true,
        ]);
});

it("tells the dashboard why the alert rules can't be read", function (): void {
    config()->set('spectra.alerts.rules', [['name' => 'Broken', 'metric' => 'nope', 'above' => 1]]);

    expect(app()->call([resolve(AlertsController::class), '__invoke'])->toArray()['error'])->toContain('unknown metric');
});

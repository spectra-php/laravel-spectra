<?php

declare(strict_types=1);

/**
 * Shared dashboards: read-only pages for people outside the dashboard. Who gets
 * in, whose data they see (only the saved dashboard and the logged-in viewer
 * decide that, never the request), and what a response may never contain.
 */
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spectra\Contracts\DashboardTrackableResolver;
use Spectra\Enums\DashboardSection;
use Spectra\Enums\DashboardWidget;
use Spectra\Facades\Spectra;
use Spectra\Models\SpectraBudget;
use Spectra\Models\SpectraDashboard;
use Spectra\Models\SpectraRequest;
use Spectra\Models\SpectraScore;
use Spectra\Models\SpectraSpan;
use Spectra\SpectraServiceProvider;
use Spectra\Support\DashboardAssets;
use Workbench\App\Models\User;

/** A trackable that isn't the logged-in user, with an id that can collide with a user's. */
#[Unguarded]
#[Table(name: 'users')]
class DashboardTeam extends Model
{
    use HasFactory;

    public function getMorphClass(): string
    {
        return 'team';
    }
}

beforeEach(function (): void {
    config()->set('spectra.dashboards.enabled', value: true);

    Route::get('/login', fn (): string => 'login')->name('login');
});

function dashboardViewer(string $name = 'Viewer'): User
{
    return User::query()->create(['name' => $name, 'email' => fake()->unique()->safeEmail(), 'password' => 'secret']);
}

function dashboardFor(Model $target, array $attributes = []): SpectraDashboard
{
    return SpectraDashboard::query()->create([
        'name' => 'Usage',
        'trackable_type' => $target->getMorphClass(),
        'trackable_id' => (string) $target->getKey(),
        'widgets' => [['type' => 'stats', 'size' => 'full']],
        ...$attributes,
    ]);
}

function dashboardCall(Model $trackable, array $attributes = []): SpectraRequest
{
    return SpectraRequest::factory()->create([
        'trackable_type' => $trackable->getMorphClass(),
        'trackable_id' => (string) $trackable->getKey(),
        'provider' => 'openai',
        'model' => 'gpt-4o',
        'status_code' => 200,
        'error_type' => null,
        'prompt_tokens' => 10,
        'completion_tokens' => 5,
        'total_cost_in_cents' => 123.45,
        'created_at' => now(),
        ...$attributes,
    ]);
}

function dashboardData(SpectraDashboard $dashboard, string $query = ''): TestResponse
{
    return test()->getJson("/spectra/dashboards/{$dashboard->id}/data{$query}");
}

function dashboardWidgetData(TestResponse $response, string $type): mixed
{
    return collect($response->json('widgets'))->firstWhere('type', $type)['data'] ?? null;
}

describe('who gets in', function (): void {
    it('shows the trackable its own dashboard', function (): void {
        $user = dashboardViewer();
        dashboardCall($user);

        $this->actingAs($user);
        $response = dashboardData(dashboardFor($user));

        $response->assertOk();

        expect(dashboardWidgetData($response, 'stats')['total_requests'])->toBe(1);
    });

    it("shows the trackable its dashboard on the domain Spectra's own dashboard is served on", function (): void {
        // Laravel 13 tries a route with a domain first, so the admin page's catch-all must leave these paths alone.
        config()->set('spectra.dashboard.domain', 'spectra.example.test');
        app()->register(SpectraServiceProvider::class, force: true);
        $user = dashboardViewer();
        $dashboard = dashboardFor($user);
        dashboardCall($user);

        $this->actingAs($user);

        $this->get("http://spectra.example.test/spectra/dashboards/{$dashboard->id}")->assertOk()->assertViewIs('spectra::viewer');
        expect(dashboardWidgetData($this->getJson("http://spectra.example.test/spectra/dashboards/{$dashboard->id}/data"), 'stats')['total_requests'])->toBe(1);
    });

    it('refuses a logged-in user the dashboard is not for', function (): void {
        $owner = dashboardViewer();
        $other = dashboardViewer();

        $this->actingAs($other);

        dashboardData(dashboardFor($owner))->assertForbidden();
    });

    it('sends a guest to the login page', function (): void {
        $dashboard = dashboardFor(dashboardViewer());

        $this->get("/spectra/dashboards/{$dashboard->id}")->assertRedirect('/login');
    });

    it("answers a guest's data request with a 401", function (): void {
        dashboardData(dashboardFor(dashboardViewer()))->assertUnauthorized();
    });

    it('still refuses a guest when the app removes auth from the middleware', function (): void {
        $this->withoutMiddleware(Authenticate::class);

        dashboardData(dashboardFor(dashboardViewer()))->assertForbidden();
    });

    it('does not open the dashboard API to a viewer', function (): void {
        $user = dashboardViewer();
        dashboardFor($user);

        $this->actingAs($user);

        $this->getJson("/spectra/api/trackables/view/{$user->id}?type=".urlencode($user->getMorphClass()))->assertForbidden();
        $this->getJson('/spectra/api/requests')->assertForbidden();
    });

    it('answers 404 when shared dashboards are off', function (): void {
        config()->set('spectra.dashboards.enabled', value: false);
        $user = dashboardViewer();

        $this->actingAs($user);

        dashboardData(dashboardFor($user))->assertNotFound();
    });

    it('answers 404 for a paused dashboard', function (): void {
        $user = dashboardViewer();

        $this->actingAs($user);

        dashboardData(dashboardFor($user, ['is_active' => false]))->assertNotFound();
    });

    it('leaves an id that is not a uuid to the dashboard, which refuses a viewer', function (): void {
        $this->actingAs(dashboardViewer());

        $this->getJson('/spectra/dashboards/not-a-uuid/data')->assertForbidden();
    });

    it('opens the page for the trackable, with none of the admin bundle or its version', function (): void {
        $user = dashboardViewer();
        $dashboard = dashboardFor($user, ['name' => 'Acme usage']);

        $this->actingAs($user);
        $response = $this->get("/spectra/dashboards/{$dashboard->id}");

        $response->assertOk()->assertSee('Acme usage')->assertSee($dashboard->id, false)->assertDontSee('maintenance/prune', false);
        expect(DashboardAssets::viewerScriptVariables())
            ->version->toBe('')
            ->csrfToken->toBeNull();
    });

    it('refuses the page to a logged-in user it is not for', function (): void {
        $dashboard = dashboardFor(dashboardViewer());

        $this->actingAs(dashboardViewer());

        $this->get("/spectra/dashboards/{$dashboard->id}")->assertForbidden();
    });
});

describe('whose data', function (): void {
    it('ignores a type and id in the query string', function (): void {
        $viewer = dashboardViewer();
        $victim = dashboardViewer();
        dashboardCall($victim);

        $this->actingAs($viewer);
        $response = dashboardData(dashboardFor($viewer), "?type={$victim->getMorphClass()}&id={$victim->id}&trackable_id={$victim->id}");

        expect(dashboardWidgetData($response, 'stats')['total_requests'])->toBe(0);
    });

    it('does not mix a user and a team with the same id', function (): void {
        $user = dashboardViewer();
        dashboardCall($user);
        dashboardCall($user, ['trackable_type' => 'team']);

        $this->actingAs($user);
        $response = dashboardData(dashboardFor($user));

        expect(dashboardWidgetData($response, 'stats')['total_requests'])->toBe(1);
    });

    it('refuses a user on a dashboard for another type with the same id', function (): void {
        $user = dashboardViewer();
        $team = (new DashboardTeam)->forceFill(['id' => $user->id]);

        $this->actingAs($user);

        dashboardData(dashboardFor($team))->assertForbidden();
    });

    it('matches a viewer through a morph map', function (): void {
        Relation::morphMap(['member' => User::class]);
        $user = dashboardViewer();
        dashboardCall($user);

        $this->actingAs($user);
        $response = dashboardData(dashboardFor($user));

        expect(dashboardWidgetData($response, 'stats')['total_requests'])->toBe(1);

    })->after(fn (): array => Relation::$morphMap = []);

    it('lets an app resolve a team for its members', function (): void {
        $user = dashboardViewer();
        $team = (new DashboardTeam)->forceFill(['id' => 900, 'name' => 'Acme']);
        dashboardCall($team);

        $this->app->bind(DashboardTrackableResolver::class, fn (): DashboardTrackableResolver => new readonly class($team) implements DashboardTrackableResolver
        {
            public function __construct(private Model $team) {}

            public function resolve(Authenticatable $viewer, string $type, string $id): Model
            {
                return $this->team;
            }
        });

        $this->actingAs($user);
        $response = dashboardData(dashboardFor($team));

        expect(dashboardWidgetData($response, 'stats')['total_requests'])->toBe(1)
            ->and($response->json('trackable_name'))->toBe('Acme');
    });

    it('refuses a resolver that answers with a trackable the dashboard is not for', function (): void {
        $user = dashboardViewer();
        $intended = (new DashboardTeam)->forceFill(['id' => 900]);
        $wrong = (new DashboardTeam)->forceFill(['id' => 901]);

        $this->app->bind(DashboardTrackableResolver::class, fn (): DashboardTrackableResolver => new readonly class($wrong) implements DashboardTrackableResolver
        {
            public function __construct(private Model $wrong) {}

            public function resolve(Authenticatable $viewer, string $type, string $id): Model
            {
                return $this->wrong;
            }
        });

        $this->actingAs($user);

        dashboardData(dashboardFor($intended))->assertForbidden();
    });
});

describe('what a response may contain', function (): void {
    function everyWidget(): array
    {
        return collect(['stats', 'cost_trend', 'requests_trend', 'usage_by_model', 'usage_by_provider', 'recent_requests', 'budget', 'performance', 'scores'])
            ->map(fn (string $type): array => ['type' => $type, 'size' => 'full'])
            ->all();
    }

    it("never sends a call's prompt, response, metadata or ids", function (): void {
        $user = dashboardViewer();
        $call = dashboardCall($user, [
            'request' => ['messages' => [['role' => 'system', 'content' => 'TOP-SECRET-PROMPT']]],
            'response' => ['choices' => [['message' => ['content' => 'TOP-SECRET-REPLY']]]],
            'metadata' => ['note' => 'TOP-SECRET-METADATA'],
            'trace_id' => 'TOP-SECRET-TRACE',
        ]);

        $this->actingAs($user);
        $body = dashboardData(dashboardFor($user, ['widgets' => everyWidget(), 'sections' => ['costs']]))->getContent();

        expect($body)->not->toContain('TOP-SECRET')
            ->and($body)->not->toContain($call->id);
    });

    it('sends no cost value when the dashboard hides costs', function (): void {
        $user = dashboardViewer();
        dashboardCall($user, ['total_cost_in_cents' => 987.65]);
        SpectraBudget::query()->create([
            'budgetable_type' => $user->getMorphClass(),
            'budgetable_id' => (string) $user->id,
            'monthly_limit' => 54321,
            'monthly_token_limit' => 5000,
        ]);

        $this->actingAs($user);
        $response = dashboardData(dashboardFor($user, ['widgets' => everyWidget()]));

        expect($response->getContent())->not->toContain('987.65')->not->toContain('54321')
            ->and(collect($response->json('widgets'))->pluck('type'))->not->toContain('cost_trend')
            ->and(dashboardWidgetData($response, 'stats')['total_cost'])->toBeNull()
            ->and(dashboardWidgetData($response, 'usage_by_model')[0]['cost'])->toBeNull()
            ->and(dashboardWidgetData($response, 'usage_by_provider')['providers'][0]['cost'])->toBeNull()
            ->and(dashboardWidgetData($response, 'stats')['cost_by_model_type'])->toBeNull()
            ->and(collect(dashboardWidgetData($response, 'budget'))->pluck('metric')->all())->toBe(['tokens']);
    });

    it('sends costs when the dashboard shows them', function (): void {
        $user = dashboardViewer();
        dashboardCall($user, ['total_cost_in_cents' => 987.65]);

        $this->actingAs($user);
        $response = dashboardData(dashboardFor($user, ['widgets' => everyWidget(), 'sections' => ['costs']]));

        expect(dashboardWidgetData($response, 'stats')['total_cost'])->toEqualWithDelta(987.65, 0.001)
            ->and(dashboardWidgetData($response, 'cost_trend')[0]['cost'])->toEqualWithDelta(987.65, 0.001);
    });

    it('sends the requests per day for the requests card', function (): void {
        // Mid-year, so both days fall inside "this year" on every day the suite runs.
        $this->travelTo('2026-06-15 12:00:00');
        $user = dashboardViewer();
        dashboardCall($user, ['created_at' => now()->subDays(2)]);
        dashboardCall($user, ['created_at' => now()->subDays(2)]);
        dashboardCall($user, ['created_at' => now()]);

        $this->actingAs($user);
        $response = dashboardData(dashboardFor($user), '?period=year');

        expect(dashboardWidgetData($response, 'stats')['request_trend'])->toBe([2, 1]);
    });

    it("shows performance from the trackable's own calls only", function (): void {
        $user = dashboardViewer();
        $other = dashboardViewer();
        dashboardCall($user, ['latency_ms' => 100]);
        dashboardCall($user, ['status_code' => 500, 'latency_ms' => 100]);
        dashboardCall($other, ['latency_ms' => 90000]);
        dashboardCall($other, ['model' => 'theirs-only', 'latency_ms' => 90000]);

        $this->actingAs($user);
        $response = dashboardData(dashboardFor($user, ['widgets' => [['type' => 'performance', 'size' => 'full']]]));
        $rows = dashboardWidgetData($response, 'performance');

        expect($rows)->toHaveCount(1)
            ->and($rows[0]['model'])->toBe('gpt-4o')
            ->and($rows[0]['request_count'])->toBe(2)
            ->and($rows[0]['failed_count'])->toBe(1)
            ->and($rows[0]['latency_p99'])->toBe(100);
    });

    it("shows scores on the trackable's own calls, traces and conversations only", function (): void {
        $user = dashboardViewer();
        $other = dashboardViewer();
        $call = dashboardCall($user, ['trace_id' => 'trace-mine', 'conversation_id' => 'chat-mine']);
        $theirs = dashboardCall($other, ['trace_id' => 'trace-theirs', 'conversation_id' => 'chat-theirs']);
        $score = fn (array $attributes) => SpectraScore::query()->create(['type' => 'numeric', 'value' => 1, 'source' => 'api', 'comment' => 'TOP-SECRET-COMMENT', ...$attributes]);
        $score(['name' => 'on_my_call', 'request_id' => $call->id]);
        $score(['name' => 'on_my_trace', 'trace_id' => 'trace-mine']);
        $score(['name' => 'on_my_chat', 'conversation_id' => 'chat-mine']);
        $score(['name' => 'on_their_call', 'request_id' => $theirs->id]);
        $score(['name' => 'on_their_trace', 'trace_id' => 'trace-theirs']);
        $score(['name' => 'on_nothing']);

        $this->actingAs($user);
        $response = dashboardData(dashboardFor($user, ['widgets' => [['type' => 'scores', 'size' => 'full']]]));

        expect(collect(dashboardWidgetData($response, 'scores'))->pluck('name')->sort()->values()->all())->toBe(['on_my_call', 'on_my_chat', 'on_my_trace'])
            ->and($response->getContent())->not->toContain('TOP-SECRET');
    });

    it('leaves out the score of a trace or conversation someone else is part of', function (): void {
        $user = dashboardViewer();
        $other = dashboardViewer();
        foreach ([$user, $other] as $person) {
            dashboardCall($person, ['trace_id' => 'trace-shared', 'conversation_id' => 'chat-shared']);
        }
        SpectraScore::query()->create(['name' => 'on_shared_trace', 'type' => 'numeric', 'value' => 1, 'source' => 'api', 'trace_id' => 'trace-shared']);
        SpectraScore::query()->create(['name' => 'on_shared_chat', 'type' => 'numeric', 'value' => 1, 'source' => 'api', 'conversation_id' => 'chat-shared']);

        $this->actingAs($user);
        $response = dashboardData(dashboardFor($user, ['widgets' => [['type' => 'scores', 'size' => 'full']]]));

        expect(dashboardWidgetData($response, 'scores'))->toBe([]);
    });

    it("breaks the trackable's requests down by provider and by model type", function (): void {
        $user = dashboardViewer();
        dashboardCall($user, ['model_type' => 'text']);
        dashboardCall($user, ['model_type' => 'text']);
        dashboardCall($user, ['model_type' => 'image', 'provider' => 'google']);
        dashboardCall(dashboardViewer(), ['model_type' => 'video', 'provider' => 'xai']);

        $this->actingAs($user);
        $response = dashboardData(dashboardFor($user, ['widgets' => [['type' => 'usage_by_provider', 'size' => 'half']]]));
        $breakdown = dashboardWidgetData($response, 'usage_by_provider');

        expect(collect($breakdown['providers'])->pluck('provider')->sort()->values()->all())->toBe(['google', 'openai'])
            ->and(collect($breakdown['model_types'])->pluck('count', 'model_type')->all())->toEqual(['image' => 1, 'text' => 2]);
    });

    it('lists only the latest ten calls, as the Overview does', function (): void {
        $user = dashboardViewer();
        foreach (range(1, 12) as $index) {
            dashboardCall($user);
        }

        $this->actingAs($user);
        $response = dashboardData(dashboardFor($user, ['widgets' => [['type' => 'recent_requests', 'size' => 'half']]]));

        expect(dashboardWidgetData($response, 'recent_requests'))->toHaveCount(10);
    });

    it('lists only the five most used models, as the Overview does', function (): void {
        $user = dashboardViewer();
        foreach (range(1, 12) as $index) {
            dashboardCall($user, ['model' => 'model-'.($index % 7)]);
        }

        $this->actingAs($user);
        $response = dashboardData(dashboardFor($user, ['widgets' => [['type' => 'usage_by_model', 'size' => 'half']]]));

        expect(dashboardWidgetData($response, 'usage_by_model'))->toHaveCount(5);
    });

    it('queries only the widgets on the dashboard, in the saved order', function (): void {
        $user = dashboardViewer();
        dashboardCall($user);

        $this->actingAs($user);
        $response = dashboardData(dashboardFor($user, ['widgets' => [
            ['type' => 'recent_requests', 'size' => 'half'],
            ['type' => 'stats', 'size' => 'full'],
        ]]));

        expect(collect($response->json('widgets'))->pluck('type')->all())->toBe(['recent_requests', 'stats'])
            ->and($response->json('widgets.0.size'))->toBe('half');
    });

    it('keeps the headline cards full width, whatever was saved', function (): void {
        $user = dashboardViewer();

        $this->actingAs($user);
        $response = dashboardData(dashboardFor($user, ['widgets' => [['type' => 'stats', 'size' => 'half'], ['type' => 'budget', 'size' => 'half']]]));

        expect($response->json('widgets.0.size'))->toBe('full')
            ->and($response->json('widgets.1.size'))->toBe('half');
    });

    it('skips a widget type it does not know', function (): void {
        $user = dashboardViewer();

        $this->actingAs($user);
        $response = dashboardData(dashboardFor($user, ['widgets' => [['type' => 'removed_widget', 'size' => 'full']]]));

        $response->assertOk();

        expect($response->json('widgets'))->toBe([]);
    });

    it('marks a 2xx call with an error as failed in the recent requests', function (): void {
        $user = dashboardViewer();
        dashboardCall($user, ['status_code' => 200, 'error_type' => 'stream_interrupted']);

        $this->actingAs($user);
        $response = dashboardData(dashboardFor($user, ['widgets' => [['type' => 'recent_requests', 'size' => 'full']]]));

        expect(dashboardWidgetData($response, 'recent_requests')[0]['failed'])->toBeTrue();
    });
});

describe('the period', function (): void {
    it("starts on the dashboard's default period", function (): void {
        $user = dashboardViewer();
        dashboardCall($user, ['created_at' => now()->subDays(40)]);
        $dashboard = dashboardFor($user, ['default_period' => 'today']);

        $this->actingAs($user);
        $default = dashboardData($dashboard);

        expect($default->json('period'))->toBe('today')
            ->and(dashboardWidgetData($default, 'stats')['total_requests'])->toBe(0);
    });

    it('switches to the preset in the query string', function (): void {
        $user = dashboardViewer();
        $dashboard = dashboardFor($user, ['default_period' => 'today']);

        $this->actingAs($user);
        $year = dashboardData($dashboard, '?period=year');

        expect($year->json('period'))->toBe('year');
    });

    it('rejects all time', function (): void {
        $user = dashboardViewer();

        $this->actingAs($user);

        dashboardData(dashboardFor($user), '?period=all')->assertUnprocessable();
    });

    it('ignores custom dates', function (): void {
        $user = dashboardViewer();
        dashboardCall($user, ['created_at' => now()->subYears(3)]);

        $this->actingAs($user);
        $response = dashboardData(dashboardFor($user), '?start_date=2000-01-01&end_date=2100-01-01');

        expect(dashboardWidgetData($response, 'stats')['total_requests'])->toBe(0);
    });
});

describe('designing them', function (): void {
    function dashboardInput(array $input = []): array
    {
        return [
            'name' => 'Usage',
            'trackable_type' => (new User)->getMorphClass(),
            'trackable_id' => (string) dashboardViewer()->id,
            'widgets' => [['type' => 'stats', 'size' => 'full']],
            'default_period' => 'month',
            'is_active' => true,
            ...$input,
        ];
    }

    beforeEach(function (): void {
        Gate::define('viewSpectra', fn ($user = null): true => true);
        Gate::define('manageSpectra', fn ($user = null): true => true);
    });

    it('saves a dashboard under the id it answers with', function (): void {
        $id = $this->postJson('/spectra/api/dashboards', dashboardInput())->assertCreated()->json('id');

        expect(SpectraDashboard::query()->sole()->id)->toBe($id);
    });

    it('names the trackables of a long list in one query', function (): void {
        foreach (['Ada', 'Grace', 'Edsger'] as $name) {
            dashboardFor(dashboardViewer($name));
        }
        $userQueries = 0;
        DB::listen(function (QueryExecuted $query) use (&$userQueries): void {
            $userQueries += Str::isMatch('/from ["`]users/', $query->sql) ? 1 : 0;
        });

        $names = collect($this->getJson('/spectra/api/dashboards')->assertOk()->json('dashboards'))->pluck('trackable_name');

        expect($names->sort()->values()->all())->toBe(['Ada', 'Edsger', 'Grace'])
            ->and($userQueries)->toBe(1);
    });

    it('lists a dashboard with its URL', function (): void {
        $dashboard = dashboardFor(dashboardViewer());

        $listed = $this->getJson('/spectra/api/dashboards')->assertOk();

        expect($listed->json('dashboards.0.id'))->toBe($dashboard->id)
            ->and($listed->json('dashboards.0.url'))->toEndWith("/spectra/dashboards/{$dashboard->id}");
    });

    it('renames a dashboard', function (): void {
        $dashboard = dashboardFor(dashboardViewer());

        $this->putJson("/spectra/api/dashboards/{$dashboard->id}", dashboardInput(['name' => 'Renamed']))->assertOk();

        expect($dashboard->refresh()->name)->toBe('Renamed');
    });

    it('deletes a dashboard', function (): void {
        $dashboard = dashboardFor(dashboardViewer());

        $this->deleteJson("/spectra/api/dashboards/{$dashboard->id}")->assertOk();

        expect(SpectraDashboard::query()->count())->toBe(0);
    });

    it('refuses someone with only viewSpectra', function (): void {
        Gate::define('manageSpectra', fn ($user = null): false => false);
        $dashboard = dashboardFor(dashboardViewer());

        $listed = $this->getJson('/spectra/api/dashboards')->assertOk();

        expect($listed->json('allowed'))->toBeFalse()->and($listed->json('dashboards'))->toBe([]);
        $this->postJson('/spectra/api/dashboards', dashboardInput())->assertForbidden();
        $this->putJson("/spectra/api/dashboards/{$dashboard->id}", dashboardInput())->assertForbidden();
        $this->deleteJson("/spectra/api/dashboards/{$dashboard->id}")->assertForbidden();
        $this->getJson("/spectra/api/dashboards/{$dashboard->id}/preview")->assertForbidden();
    });

    it('says when the migration has not run, instead of failing', function (): void {
        Schema::drop('spectra_dashboards');

        $listed = $this->getJson('/spectra/api/dashboards')->assertOk();

        expect($listed->json('migrated'))->toBeFalse()->and($listed->json('dashboards'))->toBe([]);
    });

    it('refuses writes when shared dashboards are off', function (): void {
        config()->set('spectra.dashboards.enabled', value: false);

        $this->postJson('/spectra/api/dashboards', dashboardInput())->assertForbidden();
    });

    it('rejects a type that is not an Eloquent model', function (): void {
        $this->postJson('/spectra/api/dashboards', dashboardInput(['trackable_type' => 'stdClass']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('trackable_type');
    });

    it('saves a class name as the morph alias, so its trackable can open the page', function (): void {
        Relation::morphMap(['member' => User::class]);
        $user = dashboardViewer();

        $id = $this->postJson('/spectra/api/dashboards', dashboardInput(['trackable_type' => User::class, 'trackable_id' => (string) $user->id]))
            ->assertCreated()
            ->json('id');

        expect(SpectraDashboard::query()->findOrFail($id)->trackable_type)->toBe('member');
        $this->actingAs($user)->get("/spectra/dashboards/{$id}")->assertOk();
    })->after(fn (): array => Relation::$morphMap = []);

    it('repairs a class name saved earlier when the dashboard is changed', function (): void {
        Relation::morphMap(['member' => User::class]);
        $dashboard = dashboardFor(dashboardViewer(), ['trackable_type' => User::class]);

        $this->putJson("/spectra/api/dashboards/{$dashboard->id}", dashboardInput(['trackable_type' => User::class]))->assertOk();

        expect($dashboard->refresh()->trackable_type)->toBe('member');
    })->after(fn (): array => Relation::$morphMap = []);

    it('rejects an id with no trackable behind it', function (): void {
        $this->postJson('/spectra/api/dashboards', dashboardInput(['trackable_id' => '99999']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('trackable_id');
    });

    it('rejects an unknown widget, a repeated widget and an unknown size', function (array $widgets): void {
        $this->postJson('/spectra/api/dashboards', dashboardInput(['widgets' => $widgets]))->assertUnprocessable();
    })->with([
        'unknown widget' => [[['type' => 'raw_prompts', 'size' => 'full']]],
        'repeated widget' => [[['type' => 'stats', 'size' => 'full'], ['type' => 'stats', 'size' => 'half']]],
        'unknown size' => [[['type' => 'stats', 'size' => 'huge']]],
    ]);

    it("previews what the dashboard's trackable would see", function (): void {
        $user = dashboardViewer();
        dashboardCall($user);
        dashboardCall(dashboardViewer());

        $response = $this->getJson('/spectra/api/dashboards/'.dashboardFor($user)->id.'/preview')->assertOk();

        expect(dashboardWidgetData($response, 'stats')['total_requests'])->toBe(1);
    });

    it('requires a trackable id', function (): void {
        $this->postJson('/spectra/api/dashboards', dashboardInput(['trackable_id' => null]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('trackable_id');
    });
});

describe('from code', function (): void {
    it('creates a dashboard for a model, and gives its URL', function (): void {
        $user = dashboardViewer();

        $dashboard = Spectra::dashboard()->create('Usage', $user, widgets: ['stats', ['type' => DashboardWidget::RecentRequests, 'size' => 'half']], sections: ['costs']);

        expect($dashboard->trackable_type)->toBe($user->getMorphClass())
            ->and($dashboard->trackable_id)->toBe((string) $user->id)
            ->and($dashboard->widgets)->toEqual([['type' => 'stats', 'size' => 'full'], ['type' => 'recent_requests', 'size' => 'half']])
            ->and($dashboard->showsCosts())->toBeTrue()
            ->and($dashboard->url())->toEndWith("/spectra/dashboards/{$dashboard->id}");
    });

    it('creates a dashboard from a type and an id', function (): void {
        $user = dashboardViewer();

        $dashboard = Spectra::dashboard()->create('Usage', User::class, trackableId: $user->id);

        expect($dashboard->trackable_type)->toBe($user->getMorphClass())
            ->and($dashboard->trackable_id)->toBe((string) $user->id);
    });

    it('stores the morph alias when given the class', function (): void {
        Relation::morphMap(['member' => User::class]);

        $dashboard = Spectra::dashboard()->create('Usage', User::class, trackableId: dashboardViewer()->id);

        expect($dashboard->trackable_type)->toBe('member');
    })->after(fn (): array => Relation::$morphMap = []);

    it('starts on the default widgets and hides costs', function (): void {
        $dashboard = Spectra::dashboard()->create('Usage', dashboardViewer());

        expect(collect($dashboard->widgets)->pluck('type')->all())->toBe(['stats', 'requests_trend', 'recent_requests'])
            ->and($dashboard->showsCosts())->toBeFalse();
    });

    it('changes the same dashboard when created again, keeping its URL', function (): void {
        $user = dashboardViewer();

        $first = Spectra::dashboard()->create('Usage', $user);
        $second = Spectra::dashboard()->create('Usage', $user, widgets: ['budget'], period: 'week');

        expect($second->id)->toBe($first->id)
            ->and(SpectraDashboard::query()->count())->toBe(1)
            ->and($second->fresh()->default_period)->toBe('week');
    });

    it('keeps dashboards apart by name and by trackable', function (): void {
        $user = dashboardViewer();
        Spectra::dashboard()->create('Usage', $user);
        Spectra::dashboard()->create('Usage', dashboardViewer());
        Spectra::dashboard()->create('Costs', $user);

        expect(SpectraDashboard::query()->count())->toBe(3);
    });

    it('rejects wrong arguments', function (Closure $call, string $message): void {
        expect(fn () => $call(dashboardViewer()))->toThrow(InvalidArgumentException::class, $message);
    })->with([
        'empty name' => [fn (User $user) => Spectra::dashboard()->create(' ', $user), 'needs a name'],
        'model and id' => [fn (User $user) => Spectra::dashboard()->create('Usage', $user, trackableId: 1), 'not both'],
        'unsaved model' => [fn () => Spectra::dashboard()->create('Usage', new User), 'saved trackable'],
        'not a model' => [fn () => Spectra::dashboard()->create('Usage', 'stdClass'), 'not an Eloquent model'],
        'type without an id' => [fn () => Spectra::dashboard()->create('Usage', User::class), 'for one trackable'],
        'missing id' => [fn () => Spectra::dashboard()->create('Usage', User::class, trackableId: 99999), 'has the id'],
        'unknown widget' => [fn (User $user) => Spectra::dashboard()->create('Usage', $user, widgets: ['raw_prompts']), 'Unknown dashboard widget'],
        'unknown size' => [fn (User $user) => Spectra::dashboard()->create('Usage', $user, widgets: [['type' => 'stats', 'size' => 'huge']]), 'widget size'],
        'repeated widget' => [fn (User $user) => Spectra::dashboard()->create('Usage', $user, widgets: ['stats', 'stats']), 'twice'],
        'unknown period' => [fn (User $user) => Spectra::dashboard()->create('Usage', $user, period: 'all'), 'period'],
    ]);

    it('deletes a dashboard by model and by id', function (): void {
        $first = Spectra::dashboard()->create('First', dashboardViewer());
        $second = Spectra::dashboard()->create('Second', dashboardViewer());

        expect(Spectra::dashboard()->delete($first))->toBeTrue()
            ->and(Spectra::dashboard()->delete($second->id))->toBeTrue()
            ->and(SpectraDashboard::query()->count())->toBe(0);
    });

    it('answers false when there is nothing to delete', function (string $id): void {
        expect(Spectra::dashboard()->delete($id))->toBeFalse();
    })->with(['unknown uuid' => '01a1b04c-d820-7140-bea1-3e85e8d94cfb', 'not a uuid' => 'not-a-uuid']);

    it('lists every dashboard, newest first', function (): void {
        $older = Spectra::dashboard()->create('Older', dashboardViewer());
        $older->forceFill(['created_at' => now()->subDay()])->save();
        Spectra::dashboard()->create('Newer', dashboardViewer());

        expect(Spectra::dashboard()->list()->pluck('name')->all())->toBe(['Newer', 'Older']);
    });

    it('lists the dashboards of one trackable', function (): void {
        $user = dashboardViewer();
        Spectra::dashboard()->create('Theirs', $user);
        Spectra::dashboard()->create('Someone else', dashboardViewer());

        $byModel = Spectra::dashboard()->list($user)->pluck('name')->all();
        $byId = Spectra::dashboard()->list(User::class, $user->id)->pluck('name')->all();

        expect($byModel)->toBe(['Theirs'])->and($byId)->toBe($byModel);
    });

    it('lists every dashboard for a type', function (): void {
        Spectra::dashboard()->create('First', dashboardViewer());
        Spectra::dashboard()->create('Second', dashboardViewer());
        SpectraDashboard::query()->create(['name' => 'Teams', 'trackable_type' => 'team', 'trackable_id' => '1', 'widgets' => []]);

        expect(Spectra::dashboard()->list(User::class))->toHaveCount(2);
    });

    it('keeps dashboards in memory on the fake', function (): void {
        $fake = Spectra::fake();

        $dashboard = Spectra::dashboard()->create('Usage', dashboardViewer());

        $fake->assertDashboardCreated('Usage');
        expect($dashboard->url())->toContain('/spectra/dashboards/')
            ->and(Spectra::dashboard()->list(User::class))->toHaveCount(1)
            ->and(SpectraDashboard::query()->count())->toBe(0)
            ->and(Spectra::dashboard()->delete($dashboard))->toBeTrue();
        $fake->assertDashboardDeleted($dashboard->id);
    });

    it('checks arguments on the fake too', function (): void {
        Spectra::fake();

        expect(fn () => Spectra::dashboard()->create('Usage', dashboardViewer(), widgets: ['raw_prompts']))->toThrow(InvalidArgumentException::class);
    });
});

describe('the pages in the header', function (): void {
    function dashboardWithSections(Model|string $target, array $attributes = []): SpectraDashboard
    {
        return dashboardFor($target, ['sections' => ['requests', 'traces', 'conversations', 'errors', 'costs'], ...$attributes]);
    }

    function dashboardSection(SpectraDashboard $dashboard, string $path): TestResponse
    {
        return test()->getJson("/spectra/dashboards/{$dashboard->id}/data/{$path}");
    }

    it('answers 404 for a page the admin did not turn on', function (string $path): void {
        $user = dashboardViewer();

        $this->actingAs($user);

        dashboardSection(dashboardFor($user), $path)->assertNotFound();
        $this->get('/spectra/dashboards/'.dashboardFor($user, ['name' => 'Page'])->id.'/'.explode('/', $path)[0])->assertNotFound();
    })->with(['requests', 'traces', 'conversations', 'errors', 'costs']);

    it('refuses every page to a logged-in user it is not for', function (string $path): void {
        $dashboard = dashboardWithSections(dashboardViewer());

        $this->actingAs(dashboardViewer());

        dashboardSection($dashboard, $path)->assertForbidden();
    })->with(['requests', 'traces', 'conversations', 'errors', 'costs', 'traces/some-trace', 'conversations/some-chat', 'requests/01a1b04c-d820-7140-bea1-3e85e8d94cfb']);

    it('answers a guest with a 401 on every page', function (string $path): void {
        dashboardSection(dashboardWithSections(dashboardViewer()), $path)->assertUnauthorized();
    })->with(['requests', 'traces', 'conversations', 'errors', 'costs']);

    it('opens a page directly, for a reload', function (): void {
        $user = dashboardViewer();
        $dashboard = dashboardWithSections($user);

        $this->actingAs($user);

        $this->get("/spectra/dashboards/{$dashboard->id}/traces/some-trace")->assertOk()->assertSee('window.SpectraViewer', false);
    });

    it("lists only the viewer's calls, with no id or text when messages are off", function (): void {
        $user = dashboardViewer();
        $mine = dashboardCall($user, ['request' => ['messages' => [['role' => 'user', 'content' => 'TOP-SECRET']]]]);
        dashboardCall(dashboardViewer());
        dashboardCall($user, ['trackable_type' => 'team']);

        $this->actingAs($user);
        $response = dashboardSection(dashboardWithSections($user), 'requests')->assertOk();

        expect($response->json('total'))->toBe(1)
            ->and($response->getContent())->not->toContain('TOP-SECRET')->not->toContain($mine->id);
    });

    it('never opens a call when messages are off', function (): void {
        $user = dashboardViewer();
        $call = dashboardCall($user);

        $this->actingAs($user);

        dashboardSection(dashboardWithSections($user), "requests/{$call->id}")->assertNotFound();
    });

    it("opens the viewer's call with only the user's message and the reply", function (): void {
        $user = dashboardViewer();
        $call = dashboardCall($user, [
            'request' => ['messages' => [['role' => 'system', 'content' => 'TOP-SECRET-SYSTEM'], ['role' => 'user', 'content' => 'Where is my order?']], 'tools' => [['name' => 'TOP-SECRET-TOOL']]],
            'response' => ['choices' => [['message' => ['role' => 'assistant', 'content' => 'On its way.']]]],
        ]);

        $this->actingAs($user);
        $response = dashboardSection(dashboardWithSections($user, ['show_messages' => true]), "requests/{$call->id}")->assertOk();

        expect($response->json('prompt'))->toBe('Where is my order?')
            ->and($response->getContent())->not->toContain('TOP-SECRET');
    });

    it("never opens another user's call, even with messages on", function (): void {
        $user = dashboardViewer();
        $theirs = dashboardCall(dashboardViewer());

        $this->actingAs($user);

        dashboardSection(dashboardWithSections($user, ['show_messages' => true]), "requests/{$theirs->id}")->assertNotFound();
    });

    it("lists a trace only when every call in it is the viewer's", function (): void {
        $user = dashboardViewer();
        dashboardCall($user, ['trace_id' => 'all-mine']);
        dashboardCall($user, ['trace_id' => 'all-mine']);
        dashboardCall($user, ['trace_id' => 'shared']);
        dashboardCall(dashboardViewer(), ['trace_id' => 'shared']);
        dashboardCall($user, ['trace_id' => 'half-unattributed']);
        dashboardCall($user, ['trace_id' => 'half-unattributed', 'trackable_type' => null, 'trackable_id' => null]);
        dashboardCall(dashboardViewer(), ['trace_id' => 'theirs']);

        $this->actingAs($user);
        $dashboard = dashboardWithSections($user);
        $listed = dashboardSection($dashboard, 'traces')->assertOk();

        expect(collect($listed->json('data'))->pluck('trace_id')->all())->toBe(['all-mine'])
            ->and($listed->json('data.0.request_count'))->toBe(2);

        dashboardSection($dashboard, 'traces/all-mine')->assertOk();
        dashboardSection($dashboard, 'traces/shared')->assertNotFound();
        dashboardSection($dashboard, 'traces/half-unattributed')->assertNotFound();
        dashboardSection($dashboard, 'traces/theirs')->assertNotFound();
        dashboardSection($dashboard, 'traces/does-not-exist')->assertNotFound();
    });

    it('sends a trace without origins, route names, tool arguments or results', function (): void {
        $user = dashboardViewer();
        dashboardCall($user, ['trace_id' => 'mine', 'origin' => 'POST /TOP-SECRET-ROUTE', 'endpoint' => '/TOP-SECRET-ENDPOINT']);
        foreach ([['request', 'POST /TOP-SECRET-ROUTE'], ['tool', 'lookup_order']] as $index => [$kind, $name]) {
            SpectraSpan::query()->create([
                'trace_id' => 'mine', 'span_id' => "span{$index}", 'name' => $name, 'kind' => $kind, 'origin' => 'TOP-SECRET-ORIGIN',
                'started_at' => now(), 'ended_at' => now(), 'duration_ms' => 5, 'status' => 'error', 'error_message' => 'TOP-SECRET-ERROR',
                'attributes' => ['gen_ai.tool.call.arguments' => 'TOP-SECRET-ARGUMENTS'],
            ]);
        }

        $this->actingAs($user);
        $response = dashboardSection(dashboardWithSections($user), 'traces/mine')->assertOk();

        expect($response->getContent())->not->toContain('TOP-SECRET')
            ->and(collect($response->json('spans'))->pluck('name')->all())->toContain('Request', 'lookup_order');
    });

    it('sends no cost in traces or conversations when the dashboard hides costs', function (): void {
        $user = dashboardViewer();
        dashboardCall($user, ['trace_id' => 'mine', 'conversation_id' => 'chat', 'total_cost_in_cents' => 987.65]);

        $this->actingAs($user);
        $dashboard = dashboardWithSections($user, ['sections' => ['traces', 'conversations']]);

        foreach (['traces', 'traces/mine', 'conversations', 'conversations/chat'] as $path) {
            expect(dashboardSection($dashboard, $path)->assertOk()->getContent())->not->toContain('987.65');
        }
    });

    it("lists and opens a conversation only when every call in it is the viewer's", function (): void {
        $user = dashboardViewer();
        dashboardCall($user, ['conversation_id' => 'chat/with-slash', 'conversation_turn' => 1]);
        dashboardCall($user, ['conversation_id' => 'group-chat']);
        dashboardCall(dashboardViewer(), ['conversation_id' => 'group-chat']);

        $this->actingAs($user);
        $dashboard = dashboardWithSections($user);

        expect(collect(dashboardSection($dashboard, 'conversations')->assertOk()->json('data'))->pluck('conversation_id')->all())->toBe(['chat/with-slash']);
        dashboardSection($dashboard, 'conversations/chat/with-slash')->assertOk();
        dashboardSection($dashboard, 'conversations/group-chat')->assertNotFound();
    });

    it('adds up a whole conversation and trace, also past the calls it lists', function (string $path, string $column, int $limit): void {
        $user = dashboardViewer();
        $call = dashboardCall($user, [$column => 'long', 'started_at' => now()->subHour(), 'latency_ms' => 1000]);
        $rows = Collection::times($limit + 2, fn (int $index): array => [
            ...$call->getAttributes(),
            'id' => (string) Str::uuid7(),
            'started_at' => now()->subHour()->addSeconds($index),
        ]);
        $rows->chunk(100)->each(fn (Collection $chunk) => SpectraRequest::query()->insert($chunk->all()));

        $this->actingAs($user);
        $response = dashboardSection(dashboardWithSections($user), $path)->assertOk();

        expect($response->json('truncated'))->toBeTrue()
            ->and($response->json('request_count'))->toBe($limit + 3)
            ->and($response->json('total_tokens'))->toBe(15 * ($limit + 3))
            ->and($response->json('total_cost_in_cents'))->toEqualWithDelta(123.45 * ($limit + 3), 0.01);
    })->with([
        'a conversation' => ['conversations/long', 'conversation_id', 200],
        'a trace' => ['traces/long', 'trace_id', 500],
    ]);

    it('gives a trace the same duration in the list and on its page', function (): void {
        $this->freezeSecond();
        $user = dashboardViewer();
        // The request around the calls started two seconds before the first of them.
        SpectraSpan::query()->create([
            'trace_id' => 'mine', 'span_id' => 'root', 'name' => 'POST /ask', 'kind' => 'request',
            'started_at' => now()->subSeconds(10), 'ended_at' => now(), 'duration_ms' => 10000, 'status' => 'ok',
        ]);
        dashboardCall($user, ['trace_id' => 'mine', 'started_at' => now()->subSeconds(8), 'latency_ms' => 1500]);
        dashboardCall($user, ['trace_id' => 'mine', 'started_at' => now()->subSeconds(5), 'latency_ms' => 2000]);

        $this->actingAs($user);
        $dashboard = dashboardWithSections($user);

        expect(dashboardSection($dashboard, 'traces')->assertOk()->json('data.0.duration_ms'))->toBe(5000)
            ->and(dashboardSection($dashboard, 'traces/mine')->assertOk()->json('duration_ms'))->toBe(5000);
    });

    it("does not take a guardrail's prompt for the user's message", function (): void {
        $user = dashboardViewer();
        $turn = ['conversation_id' => 'chat', 'conversation_turn' => 1, 'model_type' => 'text', 'provider' => 'google'];
        dashboardCall($user, [...$turn, 'started_at' => now()->subSeconds(2), 'request' => [
            'contents' => [['role' => 'user', 'parts' => [['text' => 'Is this message safe?']]]],
            'generationConfig' => ['responseJsonSchema' => ['type' => 'object']],
        ]]);
        dashboardCall($user, [...$turn, 'started_at' => now()->subSecond(), 'request' => [
            'contents' => [['role' => 'user', 'parts' => [['text' => 'Where is my order?']]]],
        ]]);

        $this->actingAs($user);
        $response = dashboardSection(dashboardWithSections($user, ['show_messages' => true]), 'conversations/chat')->assertOk();

        expect($response->json('turns.0.prompt'))->toBe('Where is my order?');
    });

    it('reads the messages of a conversation in one query, however many calls it has', function (): void {
        $user = dashboardViewer();
        foreach (range(1, 4) as $turn) {
            $context = Spectra::startRequest('openai', 'gpt-4o', [
                'conversation_id' => 'chat', 'conversation_turn' => $turn, 'model_type' => 'text',
                'trackable_type' => $user->getMorphClass(), 'trackable_id' => $user->id,
                'request_data' => ['messages' => [['role' => 'user', 'content' => "Question {$turn}"]]],
            ]);
            Spectra::recordSuccess($context, ['choices' => [['message' => ['content' => "Answer {$turn}"]]]]);
        }
        $dashboard = dashboardWithSections($user, ['show_messages' => true]);
        $this->actingAs($user);
        $payloadQueries = 0;
        DB::listen(function (QueryExecuted $query) use (&$payloadQueries): void {
            $payloadQueries += Str::isMatch('/from ["`]spectra_request_payloads/', $query->sql) ? 1 : 0;
        });

        $response = dashboardSection($dashboard, 'conversations/chat')->assertOk();

        expect($response->json('turns.3.prompt'))->toBe('Question 4')
            ->and($payloadQueries)->toBe(1);
    });

    it("keeps a conversation's text back unless messages are on", function (): void {
        $user = dashboardViewer();
        dashboardCall($user, [
            'conversation_id' => 'chat',
            'conversation_turn' => 1,
            'model_type' => 'text',
            'endpoint' => '/v1/chat/completions',
            'request' => ['messages' => [['role' => 'system', 'content' => 'TOP-SECRET-SYSTEM'], ['role' => 'user', 'content' => 'CUSTOMER-TEXT']]],
            'response' => ['choices' => [['message' => ['role' => 'assistant', 'content' => 'REPLY-TEXT']]]],
        ]);

        $this->actingAs($user);
        $hidden = dashboardSection(dashboardWithSections($user), 'conversations/chat')->assertOk();
        $shown = dashboardSection(dashboardWithSections($user, ['name' => 'Messages', 'show_messages' => true]), 'conversations/chat')->assertOk();

        expect($hidden->getContent())->not->toContain('CUSTOMER-TEXT')->not->toContain('REPLY-TEXT')
            ->and($shown->json('turns.0.prompt'))->toBe('CUSTOMER-TEXT')
            ->and($shown->json('turns.0.reply'))->toBe('REPLY-TEXT')
            ->and($shown->getContent())->not->toContain('TOP-SECRET');
    });

    it("groups only the viewer's failures, with the message only when messages are on", function (): void {
        $user = dashboardViewer();
        $failure = ['status_code' => 500, 'error_type' => 'server_error', 'error_message' => 'INTERNAL-DETAIL', 'error_fingerprint' => 'abc'];
        dashboardCall($user, $failure);
        dashboardCall($user);
        dashboardCall(dashboardViewer(), [...$failure, 'error_fingerprint' => 'theirs']);
        dashboardCall(dashboardViewer(), $failure);

        $this->actingAs($user);
        $hidden = dashboardSection(dashboardWithSections($user), 'errors')->assertOk();
        $shown = dashboardSection(dashboardWithSections($user, ['name' => 'Messages', 'show_messages' => true]), 'errors')->assertOk();

        expect($hidden->json('request_count'))->toBe(2)
            ->and($hidden->json('failed_count'))->toBe(1)
            ->and(collect($hidden->json('groups'))->pluck('fingerprint')->all())->toBe(['abc'])
            ->and($hidden->json('groups.0.failure_count'))->toBe(1)
            ->and($hidden->getContent())->not->toContain('INTERNAL-DETAIL')->not->toContain('server_error')
            ->and($shown->json('groups.0.message'))->toBe('INTERNAL-DETAIL');
    });

    it("adds up only the viewer's successful spend", function (): void {
        $user = dashboardViewer();
        dashboardCall($user, ['total_cost_in_cents' => 10.0]);
        dashboardCall($user, ['total_cost_in_cents' => 99.0, 'status_code' => 500]);
        dashboardCall(dashboardViewer(), ['total_cost_in_cents' => 5000.0, 'model' => 'theirs-only']);

        $this->actingAs($user);
        $response = dashboardSection(dashboardWithSections($user), 'costs')->assertOk();

        // 10 cents: the failed call and the other user's are left out.
        expect($response->json('total_cost'))->toEqualWithDelta(10.0, 0.0001)
            ->and($response->json('total_requests'))->toBe(2)
            ->and($response->getContent())->not->toContain('theirs-only');
    });

    it('rejects all time on every page with a period', function (string $path): void {
        $user = dashboardViewer();

        $this->actingAs($user);

        test()->getJson('/spectra/dashboards/'.dashboardWithSections($user)->id."/data/{$path}?period=all")->assertUnprocessable();
    })->with(['requests', 'traces', 'conversations', 'errors', 'costs']);

    it('saves the pages and message setting from the form', function (): void {
        Gate::define('viewSpectra', fn ($user = null): true => true);
        Gate::define('manageSpectra', fn ($user = null): true => true);

        $id = $this->postJson('/spectra/api/dashboards', dashboardInput(['sections' => ['traces', 'errors'], 'show_messages' => true]))->assertCreated()->json('id');

        expect(SpectraDashboard::query()->findOrFail($id)->enabledSections())->toBe(['traces', 'errors'])
            ->and(SpectraDashboard::query()->findOrFail($id)->show_messages)->toBeTrue();
    });

    it('saves the pages and message setting from code', function (): void {
        $fromCode = Spectra::dashboard()->create('Code', dashboardViewer(), sections: [DashboardSection::Requests, 'costs'], showMessages: true);

        expect($fromCode->enabledSections())->toBe(['requests', 'costs'])
            ->and($fromCode->show_messages)->toBeTrue();
    });

    it('rejects an unknown section', function (): void {
        Gate::define('viewSpectra', fn ($user = null): true => true);
        Gate::define('manageSpectra', fn ($user = null): true => true);

        $fromForm = $this->postJson('/spectra/api/dashboards', dashboardInput(['sections' => ['raw_prompts']]));

        $fromForm->assertUnprocessable();

        expect(fn () => Spectra::dashboard()->create('Code', dashboardViewer(), sections: ['raw_prompts']))->toThrow(InvalidArgumentException::class, 'Unknown dashboard section');
    });

    it('moves a dashboard that showed costs to the Costs page, and drops one for a whole type', function (): void {
        $migration = include __DIR__.'/../../database/migrations/2026_11_06_000004_drop_show_costs_and_require_trackable_id_on_spectra_dashboards_table.php';
        $migration->down();

        $row = fn (array $columns) => SpectraDashboard::query()->toBase()->insert(['id' => (string) Str::uuid(), 'trackable_type' => 'user', 'widgets' => '[]', ...$columns]);
        $row(['name' => 'Showed costs', 'trackable_id' => '1', 'show_costs' => true, 'sections' => '["traces"]']);
        $row(['name' => 'Hid costs', 'trackable_id' => '2', 'show_costs' => false]);
        $row(['name' => 'Whole type', 'trackable_id' => null, 'show_costs' => true]);

        $migration->up();

        expect(SpectraDashboard::query()->pluck('name')->sort()->values()->all())->toBe(['Hid costs', 'Showed costs'])
            ->and(SpectraDashboard::query()->where('name', 'Showed costs')->sole()->enabledSections())->toBe(['traces', 'costs'])
            ->and(SpectraDashboard::query()->where('name', 'Hid costs')->sole()->showsCosts())->toBeFalse();
    });
});

<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Gate;
use Laravel\Mcp\Server\Registrar;
use Spectra\Mcp\SpectraServer;
use Spectra\Mcp\Tools\GetConversationTool;
use Spectra\Mcp\Tools\GetCostsTool;
use Spectra\Mcp\Tools\GetErrorsTool;
use Spectra\Mcp\Tools\GetOverviewTool;
use Spectra\Mcp\Tools\GetRequestTool;
use Spectra\Mcp\Tools\GetTraceTool;
use Spectra\Mcp\Tools\GetTrackableTool;
use Spectra\Mcp\Tools\SearchRequestsTool;
use Spectra\Models\SpectraRequest;
use Spectra\SpectraServiceProvider;
use Workbench\App\Models\User;

/**
 * The MCP server a coding agent reads Spectra's stored calls through: the
 * viewSpectra gate, registration, and what each tool answers.
 */
beforeEach(function (): void {
    Gate::define('viewSpectra', fn ($user = null): true => true);
});

/**
 * Record an OpenAI chat call that sent the prompt and got the fixture's reply,
 * "Hello! How can I assist you today?".
 *
 * @param  array<string, mixed>  $response
 * @param  array<string, mixed>  $attributes
 */
function mcpChatCall(string $prompt, array $response, array $attributes = []): SpectraRequest
{
    return SpectraRequest::factory()->create([
        'endpoint' => '/v1/chat/completions',
        'request' => ['model' => 'gpt-4o', 'messages' => [['role' => 'user', 'content' => $prompt]]],
        'response' => $response,
        ...$attributes,
    ]);
}

describe('access', function (): void {
    it('hides every tool from a caller the viewSpectra gate refuses', function (): void {
        Gate::define('viewSpectra', fn ($user = null): false => false);

        SpectraServer::tools()->assertNotRegistered([
            GetConversationTool::class,
            GetCostsTool::class,
            GetErrorsTool::class,
            GetOverviewTool::class,
            GetRequestTool::class,
            GetTraceTool::class,
            GetTrackableTool::class,
            SearchRequestsTool::class,
        ]);
    });

    it('registers the local server only when it is turned on', function (): void {
        $isRegisteredOff = resolve(Registrar::class)->getLocalServer('spectra') !== null;

        config()->set('spectra.mcp.enabled', value: true);
        app()->register(SpectraServiceProvider::class, force: true);

        expect($isRegisteredOff)->toBeFalse()
            ->and(resolve(Registrar::class)->getLocalServer('spectra'))->not->toBeNull();
    });

    it('serves HTTP behind the configured middleware when mcp.web is on', function (): void {
        config()->set('spectra.mcp', ['enabled' => true, 'web' => ['enabled' => true, 'path' => 'agents/spectra', 'middleware' => ['auth']]]);
        app()->register(SpectraServiceProvider::class, force: true);

        $this->postJson('/agents/spectra')->assertUnauthorized();
    });

    it('answers no HTTP call while mcp.web is off', function (): void {
        config()->set('spectra.mcp', ['enabled' => true, 'web' => ['enabled' => false, 'path' => 'agents/spectra', 'middleware' => ['auth']]]);
        app()->register(SpectraServiceProvider::class, force: true);

        $this->postJson('/agents/spectra')->assertNotFound();
    });
});

describe('requests', function (): void {
    it('finds the failed calls of one provider', function (): void {
        $failed = SpectraRequest::factory()->create(['provider' => 'anthropic', 'status_code' => 500]);
        SpectraRequest::factory()->create(['provider' => 'anthropic']);
        SpectraRequest::factory()->create(['provider' => 'openai', 'status_code' => 500]);

        SpectraServer::tool(SearchRequestsTool::class, ['provider' => 'anthropic', 'status' => 'error'])
            ->assertOk()
            ->assertStructuredContentPath('total', 1)
            ->assertStructuredContentPath('requests.0.id', $failed->id);
    });

    it("returns a call's prompt and reply as text", function (): void {
        $call = mcpChatCall('Where is my refund?', $this->loadMockResponse('openai/completion.json'));

        SpectraServer::tool(GetRequestTool::class, ['id' => $call->id])
            ->assertOk()
            ->assertStructuredContentPath('prompt_text', 'Where is my refund?')
            ->assertStructuredContentPath('reply_text', 'Hello! How can I assist you today?');
    });

    it('cuts long text at max_chars and says how much was left out', function (): void {
        $call = mcpChatCall(str_repeat('a', 500), $this->loadMockResponse('openai/completion.json'));

        SpectraServer::tool(GetRequestTool::class, ['id' => $call->id, 'max_chars' => 200])
            ->assertOk()
            ->assertStructuredContentPath('prompt_text', str_repeat('a', 200).'… [300 more characters]');
    });

    it('answers an unknown request id with an error', function (): void {
        SpectraServer::tool(GetRequestTool::class, ['id' => '9f6b1a3e-0000-4000-8000-000000000000'])
            ->assertHasErrors(['No recorded request has the id 9f6b1a3e-0000-4000-8000-000000000000.']);
    });
});

describe('input', function (): void {
    it('refuses a filter that is not text or is half given', function (string $tool, array $arguments, string $message): void {
        SpectraServer::tool($tool, $arguments)->assertHasErrors([$message]);
    })->with([
        'a model as a list' => [GetCostsTool::class, ['model' => ['gpt-4o']], 'The model field must be a string.'],
        'a tag as a list' => [SearchRequestsTool::class, ['tag' => ['support']], 'The tag field must be a string.'],
        'a trackable id without its type' => [SearchRequestsTool::class, ['trackable_id' => '7'], 'The trackable type field is required when trackable id is present.'],
        'a period it does not know' => [GetCostsTool::class, ['period' => 'decade'], 'The selected period is invalid.'],
    ]);
});

describe('costs', function (): void {
    it('totals a month over successful calls and counts the failed and unpriced ones', function (): void {
        SpectraRequest::factory()->withCost(150.25)->create(['created_at' => '2026-09-01 00:00:00']);
        SpectraRequest::factory()->withCost(49.75)->create(['created_at' => '2026-09-30 23:59:59']);
        SpectraRequest::factory()->withCost(80)->create(['created_at' => '2026-09-15 12:00:00', 'status_code' => 500]);
        SpectraRequest::factory()->create(['model' => 'model-without-a-price', 'created_at' => '2026-09-10 12:00:00']);
        SpectraRequest::factory()->withCost(999)->create(['created_at' => '2026-10-01 00:00:00']);

        SpectraServer::tool(GetCostsTool::class, ['start_date' => '2026-09-01', 'end_date' => '2026-09-30'])
            ->assertOk()
            ->assertStructuredContentPath('range.start', '2026-09-01')
            ->assertStructuredContentPath('range.end', '2026-09-30')
            ->assertStructuredContentPath('total.formatted', '$2.00')
            ->assertStructuredContentPath('requests', 4)
            ->assertStructuredContentPath('failed_requests', 1)
            ->assertStructuredContentPath('unpriced_requests', 1);
    });

    it("breaks a trackable's spending down by month", function (): void {
        $user = User::query()->create(['name' => 'Dana', 'email' => 'dana@example.com', 'password' => 'secret']);
        SpectraRequest::factory()->forTrackable($user)->withCost(100)->create(['created_at' => '2026-08-20 10:00:00']);
        SpectraRequest::factory()->forTrackable($user)->withCost(300)->create(['created_at' => '2026-09-20 10:00:00']);
        SpectraRequest::factory()->withCost(5000)->create(['created_at' => '2026-09-21 10:00:00']);

        SpectraServer::tool(GetCostsTool::class, [
            'start_date' => '2026-08-01',
            'end_date' => '2026-09-30',
            'trackable_type' => $user->getMorphClass(),
            'trackable_id' => (string) $user->getKey(),
            'group_by' => 'month',
        ])
            ->assertOk()
            ->assertStructuredContentPath('total.cents', 400)
            ->assertStructuredContentPath('groups.0.month', '2026-08')
            ->assertStructuredContentPath('groups.1.month', '2026-09')
            ->assertStructuredContentPath('groups.1.cost.cents', 300);
    });

    it('narrows the total to a tag', function (): void {
        SpectraRequest::factory()->withCost(120)->create()->tags()->create(['name' => 'support-bot']);
        SpectraRequest::factory()->withCost(900)->create();

        SpectraServer::tool(GetCostsTool::class, ['period' => 'month', 'tag' => 'support-bot'])
            ->assertOk()
            ->assertStructuredContentPath('total.cents', 120)
            ->assertStructuredContentPath('requests', 1);
    });

    it('gives the period at a glance, with the models that have no price', function (): void {
        SpectraRequest::factory()->withCost(150)->count(2)->create();
        SpectraRequest::factory()->create(['model' => 'model-without-a-price']);

        SpectraServer::tool(GetOverviewTool::class, ['period' => 'month'])
            ->assertOk()
            ->assertStructuredContentPath('total_requests', 3)
            ->assertStructuredContentPath('total_cost.cents', 300)
            ->assertStructuredContentPath('top_models.0.count', 2)
            ->assertSee('model-without-a-price');
    });

    it("returns a trackable's cost and budget without the dashboard's can_manage", function (): void {
        $user = User::query()->create(['name' => 'Dana', 'email' => 'dana@example.com', 'password' => 'secret']);
        SpectraRequest::factory()->forTrackable($user)->withCost(100)->create();
        SpectraRequest::factory()->withCost(5000)->create();

        SpectraServer::tool(GetTrackableTool::class, ['trackable_type' => $user->getMorphClass(), 'trackable_id' => (string) $user->getKey()])
            ->assertOk()
            ->assertStructuredContentPath('total_cost.cents', 100)
            ->assertSee('budget')
            ->assertDontSee('can_manage');
    });
});

describe('traces, conversations and errors', function (): void {
    it('returns the calls of a trace with its total cost', function (): void {
        SpectraRequest::factory()->withCost(10)->create(['trace_id' => 'trace-1']);
        SpectraRequest::factory()->withCost(15)->create(['trace_id' => 'trace-1']);

        SpectraServer::tool(GetTraceTool::class, ['trace_id' => 'trace-1'])
            ->assertOk()
            ->assertStructuredContentPath('request_count', 2)
            ->assertStructuredContentPath('total_cost.cents', 25);
    });

    it("returns a conversation's turns", function (): void {
        $response = $this->loadMockResponse('openai/completion.json');
        mcpChatCall('Hi', $response, ['conversation_id' => 'chat-7', 'conversation_turn' => 1]);
        mcpChatCall('Cancel my plan', $response, ['conversation_id' => 'chat-7', 'conversation_turn' => 2]);

        SpectraServer::tool(GetConversationTool::class, ['conversation_id' => 'chat-7'])
            ->assertOk()
            ->assertStructuredContentPath('turn_count', 2)
            ->assertSee('Cancel my plan');
    });

    it('counts the failed calls of the period', function (): void {
        SpectraRequest::factory()->count(2)->create(['status_code' => 429, 'error_type' => 'rate_limit']);
        SpectraRequest::factory()->create();

        SpectraServer::tool(GetErrorsTool::class, ['period' => 'month'])
            ->assertOk()
            ->assertStructuredContentPath('request_count', 3)
            ->assertStructuredContentPath('failed_count', 2);
    });
});

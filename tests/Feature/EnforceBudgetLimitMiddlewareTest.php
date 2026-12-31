<?php

declare(strict_types=1);

use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Exceptions;
use Spectra\Http\Middleware\EnforceBudgetLimit;
use Spectra\Models\SpectraRequest;
use Spectra\Support\Budget\BudgetEnforcer;
use Workbench\App\Models\User;

/**
 * The budget middleware answers 429 when the signed-in user's hard limit is
 * exceeded, and otherwise lets the request through: for guests, with
 * enforcement off, or when the budget check itself fails.
 */
function makeBudgetRequest(User $user, array $headers = []): Request
{
    $request = Request::create('/ai/generate', 'POST');
    $request->setUserResolver(fn (): User => $user);

    foreach ($headers as $key => $value) {
        $request->headers->set($key, $value);
    }

    return $request;
}

beforeEach(function (): void {
    $this->user = User::query()->create([
        'name' => 'Budget User',
        'email' => 'budget@example.com',
        'password' => 'password',
    ]);
});

it('allows requests when the budget is within limits', function (): void {
    $this->user->configureAiBudget()
        ->dailyCostLimitInCents(1000)
        ->hardLimit()
        ->save();

    $response = resolve(EnforceBudgetLimit::class)->handle(
        makeBudgetRequest($this->user),
        fn (): ResponseFactory|Response => response('ok')
    );

    expect($response->getStatusCode())->toBe(200);
});

it('returns a 429 json error when a hard limit is exceeded', function (): void {
    $this->user->configureAiBudget()
        ->dailyCostLimitInCents(100)
        ->hardLimit()
        ->save();

    SpectraRequest::factory()
        ->forTrackable($this->user)
        ->withCost(150)
        ->create();

    $response = resolve(EnforceBudgetLimit::class)->handle(
        makeBudgetRequest($this->user, ['Accept' => 'application/json']),
        fn (): ResponseFactory|Response => response('ok')
    );

    expect($response->getStatusCode())->toBe(429)
        ->and($response->headers->get('Content-Type'))->toContain('json');

    $payload = json_decode((string) $response->getContent(), associative: true, depth: 512, flags: JSON_THROW_ON_ERROR);

    expect($payload['error'])->toBe('budget_exceeded')
        ->and($payload['limit_type'])->toBe('daily')
        ->and($payload['limit'])->toBe(100);
});

it('passes through unauthenticated requests', function (): void {
    $request = Request::create('/ai/generate', 'POST');
    $request->setUserResolver(fn (): null => null);

    $response = resolve(EnforceBudgetLimit::class)->handle($request, fn (): ResponseFactory|Response => response('ok'));

    expect($response->getStatusCode())->toBe(200);
});

it('passes through when budget enforcement is disabled', function (): void {
    config()->set('spectra.budget.enabled', value: false);

    $this->user->configureAiBudget()
        ->dailyCostLimitInCents(1)
        ->hardLimit()
        ->save();

    SpectraRequest::factory()
        ->forTrackable($this->user)
        ->withCost(500)
        ->create();

    $response = resolve(EnforceBudgetLimit::class)->handle(
        makeBudgetRequest($this->user),
        fn (): ResponseFactory|Response => response('ok')
    );

    expect($response->getStatusCode())->toBe(200);
});

it('ignores provider and model sent in the request input', function (): void {
    $this->user->configureAiBudget()
        ->dailyCostLimitInCents(1000)
        ->allowProviders(['openai'])
        ->save();
    $request = makeBudgetRequest($this->user);
    $request->merge(['provider' => 'anthropic', 'model' => ['not', 'a', 'string']]);

    $response = resolve(EnforceBudgetLimit::class)->handle($request, fn (): ResponseFactory|Response => response('ok'));

    expect($response->getStatusCode())->toBe(200);
});

it('checks the provider named in the middleware arguments', function (): void {
    $this->user->configureAiBudget()
        ->dailyCostLimitInCents(1000)
        ->allowProviders(['openai'])
        ->save();

    $response = resolve(EnforceBudgetLimit::class)->handle(
        makeBudgetRequest($this->user, ['Accept' => 'application/json']),
        fn (): ResponseFactory|Response => response('ok'),
        'anthropic',
    );

    expect($response->getStatusCode())->toBe(429);
});

it('reports a failing budget check and lets the request through', function (): void {
    Exceptions::fake();
    $enforcer = Mockery::mock(BudgetEnforcer::class);
    $enforcer->shouldReceive('enforce')->andThrow(new RuntimeException('cache is down'));

    $response = (new EnforceBudgetLimit($enforcer))->handle(
        makeBudgetRequest($this->user),
        fn (): ResponseFactory|Response => response('ok')
    );

    expect($response->getStatusCode())->toBe(200);
    Exceptions::assertReported(RuntimeException::class);
});

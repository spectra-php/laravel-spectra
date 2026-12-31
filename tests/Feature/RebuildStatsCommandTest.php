<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Spectra\Models\SpectraDailyStat;
use Spectra\Models\SpectraRequest;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * spectra:rebuild-stats sums stored requests into daily stats for a date
 * range or, once confirmed, for every day, and refuses a date it can't read
 * or a range that ends before it starts.
 */
it('rejects rebuild-stats when --from is after --to', function (): void {
    $this->artisan('spectra:rebuild-stats', ['--from' => '2026-06-30', '--to' => '2026-06-01'])
        ->expectsOutputToContain('must be before')
        ->assertFailed();
});

it('refuses a date it cannot read', function (): void {
    $this->artisan('spectra:rebuild-stats', ['--from' => 'not-a-date'])
        ->expectsOutputToContain('The from field must be a valid date.')
        ->assertFailed();
});

it('rebuilds stats for an explicit date range', function (): void {
    SpectraRequest::factory()->create([
        'provider' => 'openai',
        'model' => 'gpt-4o',
        'status_code' => 200,
        'total_cost_in_cents' => 100,
        'created_at' => now(),
    ]);

    $this->artisan('spectra:rebuild-stats', [
        '--from' => now()->subDay()->format('Y-m-d'),
        '--to' => now()->addDay()->format('Y-m-d'),
    ])->assertSuccessful();

    expect(SpectraDailyStat::query()->sum('request_count'))->toEqual(1);
});

it('rebuilds every day when a script pipes the answer in', function (string $answer, int $exitCode, int $requests): void {
    SpectraRequest::factory()->create();
    // Outside a test suite, where a prompt reads the real input.
    app()->detectEnvironment(fn (): string => 'production');
    $stdin = fopen('php://memory', 'r+');
    fwrite($stdin, "{$answer}\n");
    rewind($stdin);
    $input = new ArrayInput([]);
    $input->setStream($stdin);

    $result = Artisan::all()['spectra:rebuild-stats']->run($input, new BufferedOutput);

    expect($result)->toBe($exitCode)
        ->and(SpectraDailyStat::query()->sum('request_count'))->toEqual($requests);
})->with([
    'yes' => ['yes', 0, 1],
    'no' => ['no', 1, 0],
]);

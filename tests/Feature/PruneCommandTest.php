<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Spectra\Models\SpectraDailyStat;
use Spectra\Models\SpectraRequest;
use Spectra\Models\SpectraScore;

/**
 * spectra:prune deletes old requests and their media, keeps daily stats
 * unless asked, and refuses an option it can't read.
 */
it('deletes old requests with their media but keeps daily stats by default', function (): void {
    Storage::fake();
    Storage::put('spectra/old/0.png', 'png');

    $old = SpectraRequest::factory()->create(['created_at' => now()->subDays(3), 'media_storage_path' => ['spectra/old/0.png']]);
    $recent = SpectraRequest::factory()->create(['created_at' => now()]);
    SpectraDailyStat::query()->create(['date' => now()->subDays(30)->toDateString(), 'provider' => 'openai', 'model' => 'gpt-4o']);

    $this->artisan('spectra:prune', ['--hours' => 24, '--chunk' => 1])->assertSuccessful();

    expect(SpectraRequest::query()->pluck('id')->all())->toBe([$recent->id])
        ->and(Storage::exists('spectra/old/0.png'))->toBeFalse()
        ->and(SpectraDailyStat::query()->count())->toBe(1);
});

it('deletes nothing when an option is not a whole number', function (array $options, string $message): void {
    SpectraRequest::factory()->create(['created_at' => now()->subYear()]);

    $this->artisan('spectra:prune', $options)
        ->expectsOutputToContain($message)
        ->assertFailed();

    expect(SpectraRequest::query()->count())->toBe(1);
})->with([
    'hours as a word' => [['--hours' => 'week'], 'The hours field must be an integer.'],
    'negative hours' => [['--hours' => -1], 'The hours field must be at least 0.'],
    'an empty chunk' => [['--chunk' => 0], 'The chunk field must be at least 1.'],
    'payload hours as a word' => [['--payload-hours' => 'day'], 'The payload-hours field must be an integer.'],
]);

it('deletes every request for --hours=0', function (): void {
    SpectraRequest::factory()->create(['created_at' => now()->subMinute()]);

    $this->artisan('spectra:prune', ['--hours' => 0])->assertSuccessful();

    expect(SpectraRequest::query()->count())->toBe(0);
});

it('prunes daily stats only when given a retention', function (): void {
    SpectraDailyStat::query()->create(['date' => now()->subDays(30)->toDateString(), 'provider' => 'openai', 'model' => 'gpt-4o']);
    SpectraDailyStat::query()->create(['date' => now()->toDateString(), 'provider' => 'openai', 'model' => 'gpt-4o']);

    $this->artisan('spectra:prune', ['--stats-days' => 7])->assertSuccessful();

    expect(SpectraDailyStat::query()->count())->toBe(1);
});

it('prunes requests when the spans table does not exist yet', function (): void {
    Schema::connection(config('spectra.storage.connection'))->drop('spectra_spans');
    SpectraRequest::factory()->create(['created_at' => now()->subDays(3)]);
    SpectraDailyStat::query()->create(['date' => now()->subDays(30)->toDateString(), 'provider' => 'openai', 'model' => 'gpt-4o']);

    $this->artisan('spectra:prune', ['--stats-days' => 7])->assertSuccessful();

    expect(SpectraRequest::query()->count())->toBe(0)
        ->and(SpectraDailyStat::query()->count())->toBe(0);
});

it('prunes scores older than the cutoff', function (): void {
    SpectraScore::query()->create(['name' => 'helpful', 'type' => 'boolean', 'value' => 1, 'source' => 'user', 'trace_id' => 't1', 'created_at' => now()->subDays(3)]);
    $recent = SpectraScore::query()->create(['name' => 'helpful', 'type' => 'boolean', 'value' => 0, 'source' => 'user', 'trace_id' => 't2']);

    $this->artisan('spectra:prune', ['--hours' => 24, '--chunk' => 1])
        ->expectsOutputToContain('1 scores')
        ->assertSuccessful();

    expect(SpectraScore::query()->pluck('id')->all())->toBe([$recent->id]);
});

it('waits between the chunks of scores, as between those of requests', function (): void {
    Sleep::fake();
    foreach (range(1, 3) as $score) {
        SpectraScore::query()->create(['name' => "score-{$score}", 'type' => 'numeric', 'value' => 1, 'source' => 'api'])
            ->forceFill(['created_at' => now()->subDays(3)])->save();
    }

    $this->artisan('spectra:prune', ['--hours' => 24, '--chunk' => 2, '--pause' => 25])->assertSuccessful();

    expect(SpectraScore::query()->count())->toBe(0);
    Sleep::assertSleptTimes(2);
});

it('succeeds when the scores table does not exist yet', function (): void {
    Schema::connection(config('spectra.storage.connection'))->drop('spectra_scores');

    $this->artisan('spectra:prune')->assertSuccessful();
});

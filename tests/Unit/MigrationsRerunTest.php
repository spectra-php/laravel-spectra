<?php

declare(strict_types=1);

/**
 * Released migrations can run again against tables that already have their
 * change, as happens when a dedicated Spectra database survives the app's
 * migrate:fresh.
 */

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

function spectraMigration(string $name): object
{
    return include __DIR__."/../../database/migrations/{$name}.php";
}

it('creates only the tables a half-finished run of a create migration left out', function (string $migration, string $missing, string $kept): void {
    Schema::disableForeignKeyConstraints();
    Schema::drop($missing);
    Schema::enableForeignKeyConstraints();
    DB::table($kept)->insert(['id' => (string) Str::uuid(), 'name' => 'kept']);

    spectraMigration($migration)->up();

    expect(Schema::hasTable($missing))->toBeTrue()
        ->and(DB::table($kept)->value('name'))->toBe('kept');
})->with([
    'the first tables' => ['2026_03_01_000001_create_spectra_entries', 'spectra_requests_tags', 'spectra_tags'],
    'the evaluation tables' => ['2026_11_04_000005_create_spectra_evaluation_tables', 'spectra_eval_results', 'spectra_datasets'],
]);

it('runs the trackable id migration again without changes', function (): void {
    spectraMigration('2026_06_05_000001_change_trackable_id_to_string_on_spectra_tables')->up();

    expect(Schema::getColumnType('spectra_requests', 'trackable_id'))->toBe('varchar')
        ->and(Schema::getColumnType('spectra_daily_stats', 'trackable_id'))->toBe('varchar');
});

it('skips the trackable id migration when the tables do not exist', function (): void {
    Schema::drop('spectra_daily_stats');

    spectraMigration('2026_06_05_000001_change_trackable_id_to_string_on_spectra_tables')->up();

    expect(Schema::hasTable('spectra_daily_stats'))->toBeFalse();
});

it('runs the budgetable id migration again without changes', function (): void {
    spectraMigration('2026_11_05_000001_change_budgetable_id_to_string_on_spectra_budgets_table')->up();

    expect(Schema::getColumnType('spectra_budgets', 'budgetable_id'))->toBe('varchar');
});

it('skips the budgetable id migration when the budgets table does not exist', function (): void {
    Schema::drop('spectra_budgets');

    spectraMigration('2026_11_05_000001_change_budgetable_id_to_string_on_spectra_budgets_table')->up();

    expect(Schema::hasTable('spectra_budgets'))->toBeFalse();
});

it('runs the trace id migration again without changes', function (): void {
    spectraMigration('2026_11_05_000002_change_trace_id_to_string_on_spectra_requests_table')->up();

    expect(Schema::getColumnType('spectra_requests', 'trace_id'))->toBe('varchar');
});

it('runs the v2 columns migration again without changes', function (): void {
    spectraMigration('2026_10_15_000001_add_v2_tracking_columns_to_spectra_tables')->up();

    expect(Schema::hasColumns('spectra_requests', ['cached_tokens', 'user_agent']))->toBeTrue()
        ->and(Schema::hasColumn('spectra_daily_stats', 'total_pages'))->toBeTrue();
});

it('adds the daily stats columns a half-finished v2 run left out', function (): void {
    Schema::table('spectra_daily_stats', function (Blueprint $table): void {
        $table->dropColumn(['total_cached_tokens', 'total_cache_write_tokens', 'total_pages']);
    });

    spectraMigration('2026_10_15_000001_add_v2_tracking_columns_to_spectra_tables')->up();

    expect(Schema::hasColumns('spectra_daily_stats', ['total_cached_tokens', 'total_cache_write_tokens', 'total_pages']))->toBeTrue();
});

<?php

declare(strict_types=1);

namespace Spectra\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Guarded;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Spectra\Database\Factories\SpectraBudgetFactory;
use Spectra\Support\Value;

/**
 * The AI spending, token and request limits set for one budgetable model (a
 * user, a team), with the thresholds that raise warnings and whether a
 * breach blocks the call. Limits are stored in whole cents.
 *
 * @property string $id
 * @property string $budgetable_type
 * @property string $budgetable_id
 * @property string|null $name
 * @property int|null $daily_limit
 * @property int|null $weekly_limit
 * @property int|null $monthly_limit
 * @property int|null $total_limit
 * @property int|null $daily_token_limit
 * @property int|null $weekly_token_limit
 * @property int|null $monthly_token_limit
 * @property int|null $total_token_limit
 * @property int|null $daily_request_limit
 * @property int|null $weekly_request_limit
 * @property int|null $monthly_request_limit
 * @property int $warning_threshold
 * @property int $critical_threshold
 * @property bool $hard_limit
 * @property array<int, string>|null $allowed_providers
 * @property array<int, string>|null $allowed_models
 * @property bool $is_active
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read float|null $daily_limit_in_dollars
 * @property-read float|null $weekly_limit_in_dollars
 * @property-read float|null $monthly_limit_in_dollars
 * @property-read float|null $total_limit_in_dollars
 */
#[Guarded(['id'])]
#[UseFactory(factoryClass: SpectraBudgetFactory::class)]
class SpectraBudget extends Model
{
    /** @use HasFactory<SpectraBudgetFactory> */
    use HasFactory;

    use HasUuids;

    protected $attributes = [
        'warning_threshold' => 80,
        'critical_threshold' => 95,
        'hard_limit' => true,
        'is_active' => true,
    ];

    /**
     * Get the attributes that should be cast.
     */
    protected function casts(): array
    {
        return [
            'daily_limit' => 'integer',
            'weekly_limit' => 'integer',
            'monthly_limit' => 'integer',
            'total_limit' => 'integer',
            'daily_token_limit' => 'integer',
            'weekly_token_limit' => 'integer',
            'monthly_token_limit' => 'integer',
            'total_token_limit' => 'integer',
            'daily_request_limit' => 'integer',
            'weekly_request_limit' => 'integer',
            'monthly_request_limit' => 'integer',
            'warning_threshold' => 'integer',
            'critical_threshold' => 'integer',
            'hard_limit' => 'boolean',
            'allowed_providers' => 'array',
            'allowed_models' => 'array',
            'is_active' => 'boolean',
        ];
    }

    /**
     * Get the database connection Spectra's tables live on.
     */
    public function getConnectionName(): ?string
    {
        return Value::stringOrNull(config('spectra.storage.connection'));
    }

    /**
     * Get the model this budget belongs to.
     *
     * @return MorphTo<Model, $this>
     */
    public function budgetable(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * Scope the query to budgets that are being enforced.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    #[Scope]
    protected function active(Builder $query): Builder
    {
        return $query->where('is_active', '=', value: true);
    }

    /**
     * Store the daily spend limit in whole cents, rounded up.
     *
     * @return Attribute<int|null, mixed>
     */
    protected function dailyLimit(): Attribute
    {
        return Attribute::set(fn (mixed $value): ?int => $this->normalizeCents($value));
    }

    /**
     * Store the weekly spend limit in whole cents, rounded up.
     *
     * @return Attribute<int|null, mixed>
     */
    protected function weeklyLimit(): Attribute
    {
        return Attribute::set(fn (mixed $value): ?int => $this->normalizeCents($value));
    }

    /**
     * Store the monthly spend limit in whole cents, rounded up.
     *
     * @return Attribute<int|null, mixed>
     */
    protected function monthlyLimit(): Attribute
    {
        return Attribute::set(fn (mixed $value): ?int => $this->normalizeCents($value));
    }

    /**
     * Store the lifetime spend limit in whole cents, rounded up.
     *
     * @return Attribute<int|null, mixed>
     */
    protected function totalLimit(): Attribute
    {
        return Attribute::set(fn (mixed $value): ?int => $this->normalizeCents($value));
    }

    /**
     * Determine if the budget lets calls go to the given provider.
     */
    public function isProviderAllowed(string $provider): bool
    {
        if (blank($this->allowed_providers)) {
            return true;
        }

        return in_array($provider, $this->allowed_providers, strict: true);
    }

    /**
     * Determine if the budget lets calls use the given model.
     */
    public function isModelAllowed(string $model): bool
    {
        if (blank($this->allowed_models)) {
            return true;
        }

        return in_array($model, $this->allowed_models, strict: true);
    }

    /**
     * Get the daily spend limit in dollars, or null when there is none.
     *
     * @return Attribute<float|null, never>
     */
    protected function dailyLimitInDollars(): Attribute
    {
        return Attribute::get(fn (): ?float => $this->inDollars($this->daily_limit));
    }

    /**
     * Get the weekly spend limit in dollars, or null when there is none.
     *
     * @return Attribute<float|null, never>
     */
    protected function weeklyLimitInDollars(): Attribute
    {
        return Attribute::get(fn (): ?float => $this->inDollars($this->weekly_limit));
    }

    /**
     * Get the monthly spend limit in dollars, or null when there is none.
     *
     * @return Attribute<float|null, never>
     */
    protected function monthlyLimitInDollars(): Attribute
    {
        return Attribute::get(fn (): ?float => $this->inDollars($this->monthly_limit));
    }

    /**
     * Get the lifetime spend limit in dollars, or null when there is none.
     *
     * @return Attribute<float|null, never>
     */
    protected function totalLimitInDollars(): Attribute
    {
        return Attribute::get(fn (): ?float => $this->inDollars($this->total_limit));
    }

    /**
     * A limit stored in cents as dollars, or null when there is none.
     */
    protected function inDollars(?int $cents): ?float
    {
        return $cents ? round($cents / 100, 4) : null;
    }

    /**
     * Round a spend limit up to whole cents: null when blank, 0 when zero or negative.
     */
    protected function normalizeCents(mixed $value): ?int
    {
        if (blank($value)) {
            return null;
        }

        $numeric = Value::float($value);

        if ($numeric <= 0) {
            return 0;
        }

        return (int) ceil($numeric);
    }
}

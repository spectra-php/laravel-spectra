<?php

declare(strict_types=1);

namespace Spectra\Concerns;

use Illuminate\Database\Eloquent\Model;
use Spectra\Data\BudgetStatus;
use Spectra\Data\RemainingBudget;
use Spectra\Models\SpectraBudget;
use Spectra\Support\Budget\BudgetBuilder;
use Spectra\Support\Budget\BudgetEnforcer;
use Spectra\Support\Value;

/**
 * Budget helpers for a trackable model: set or configure its AI budget and
 * ask whether a call to a provider and model is still within it. Enforcement
 * itself lives in BudgetEnforcer; this is the model-facing entry point.
 *
 * @phpstan-require-extends Model
 */
trait HasAiBudget
{
    /**
     * Start a fluent builder for this model's AI budget.
     */
    public function configureAiBudget(): BudgetBuilder
    {
        return new BudgetBuilder($this);
    }

    /**
     * Create or update this model's AI budget with the given attributes.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function setAiBudget(array $attributes): SpectraBudget
    {
        return $this->aiBudget()->updateOrCreate(
            ['budgetable_type' => $this->getMorphClass(), 'budgetable_id' => $this->getKey()],
            $attributes
        );
    }

    /**
     * Determine if a call to the given provider and model would exceed this model's budget.
     */
    public function hasExceededBudget(string $provider, string $model): bool
    {
        $enforcer = resolve(BudgetEnforcer::class);
        $result = $enforcer->check($this, $provider, $model);

        return ! $result->allowed;
    }

    /**
     * Get the budget check result for a provider and model, using the configured defaults.
     */
    public function getBudgetStatus(?string $provider = null, ?string $model = null): BudgetStatus
    {
        $enforcer = resolve(BudgetEnforcer::class);

        return $enforcer->check(
            $this,
            $provider ?? Value::string(config('spectra.budget.default_provider'), 'openai'),
            $model ?? Value::string(config('spectra.budget.default_model'), 'gpt-5.2')
        );
    }

    /**
     * Get the spend left under each limit of this model's active budget.
     */
    public function getRemainingBudget(): RemainingBudget
    {
        $budget = $this->activeAiBudget()->first();

        if (! $budget) {
            return new RemainingBudget;
        }

        $enforcer = resolve(BudgetEnforcer::class);
        $usage = $enforcer->getUsage($this);

        return new RemainingBudget(
            daily: $budget->daily_limit ? max(0, $budget->daily_limit - $usage->dailyCost) : null,
            weekly: $budget->weekly_limit ? max(0, $budget->weekly_limit - $usage->weeklyCost) : null,
            monthly: $budget->monthly_limit ? max(0, $budget->monthly_limit - $usage->monthlyCost) : null,
            total: $budget->total_limit ? max(0, $budget->total_limit - $usage->totalCostInCents) : null,
        );
    }

    /**
     * Turn off enforcement of this model's AI budget.
     */
    public function disableAiBudget(): bool
    {
        return (bool) $this->aiBudget()->update(['is_active' => false]);
    }

    /**
     * Turn on enforcement of this model's AI budget.
     */
    public function enableAiBudget(): bool
    {
        return (bool) $this->aiBudget()->update(['is_active' => true]);
    }

    /**
     * Delete this model's AI budget.
     */
    public function removeAiBudget(): bool
    {
        return (bool) $this->aiBudget()->delete();
    }
}

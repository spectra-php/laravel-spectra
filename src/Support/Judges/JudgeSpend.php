<?php

declare(strict_types=1);

namespace Spectra\Support\Judges;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Spectra\Models\SpectraRequest;
use Spectra\Support\Value;
use stdClass;

/**
 * What each judge has spent today, for its daily limit.
 *
 * The stored calls hold the spend, but with Spectra's queue on they may be
 * saved long after a backlog of answers was graded. So each call's cost is
 * also added to a counter in the cache as it comes in, and the higher counts.
 */
class JudgeSpend
{
    /** The counter holds whole millionths of a cent, as a cache only increments integers. */
    protected const UNITS_PER_CENT = 1_000_000;

    /**
     * Get what the judge has spent today, in cents.
     */
    public function today(Judge $judge): float
    {
        return $this->ofToday([$judge])[$judge->name]['cost_in_cents'];
    }

    /**
     * Get today's calls and spend of each judge, by name.
     *
     * @param  array<array-key, Judge>  $judges
     * @return array<string, array{calls: int, cost_in_cents: float}>
     */
    public function ofToday(array $judges): array
    {
        $rows = SpectraRequest::query()
            ->toBase()
            ->selectRaw('prompt_name, COUNT(*) as call_count, SUM(total_cost_in_cents) as cost')
            ->whereIn('prompt_name', array_map(fn (Judge $judge): string => $judge->promptName(), array_values($judges)))
            ->where('created_at', '>=', today())
            ->groupBy('prompt_name')
            ->get()
            ->keyBy(fn (stdClass $row): string => Value::string($row->prompt_name));

        $spend = [];

        foreach ($judges as $judge) {
            $row = $rows->get($judge->promptName());

            $spend[$judge->name] = [
                'calls' => Value::int($row?->call_count),
                'cost_in_cents' => max(Value::float($row?->cost), $this->counted($judge)),
            ];
        }

        return $spend;
    }

    /**
     * Add the cost of a call the judge just made to today's spend.
     */
    public function add(Judge $judge, float $costInCents): void
    {
        rescue(function () use ($judge, $costInCents): void {
            Cache::add($this->key($judge), 0, Date::now()->addDays(2));
            Cache::increment($this->key($judge), (int) round($costInCents * self::UNITS_PER_CENT));
        });
    }

    /**
     * Get today's spend as counted in the cache, in cents.
     */
    protected function counted(Judge $judge): float
    {
        return rescue(fn (): float => Value::int(Cache::get($this->key($judge))) / self::UNITS_PER_CENT, 0.0);
    }

    /**
     * Get the cache key of the judge's counter for today.
     */
    protected function key(Judge $judge): string
    {
        return "spectra:judge-spend:{$judge->name}:".today()->toDateString();
    }
}

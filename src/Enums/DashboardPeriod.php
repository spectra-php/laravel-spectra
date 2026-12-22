<?php

declare(strict_types=1);

namespace Spectra\Enums;

use Carbon\CarbonInterface;

/**
 * The preset periods a dashboard screen can show, each running up to now.
 * Stored as a shared dashboard's `default_period`.
 */
enum DashboardPeriod: string
{
    case Today = 'today';
    case Week = 'week';
    case Month = 'month';
    case Year = 'year';

    /**
     * Get the moment the period starts.
     */
    public function start(): CarbonInterface
    {
        return match ($this) {
            self::Today => today(),
            self::Week => now()->startOfWeek(),
            self::Month => now()->startOfMonth(),
            self::Year => now()->startOfYear(),
        };
    }
}

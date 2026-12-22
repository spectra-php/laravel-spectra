<?php

declare(strict_types=1);

namespace Spectra\Support\Query;

/**
 * SQL for how long a group of calls took, which each database driver spells
 * differently.
 */
class DurationSql
{
    /**
     * Build the milliseconds from the start of a group's first call to the end of its last.
     *
     * A call ends at its start plus its latency (completed_at is stored to the
     * second), and rows saved before started_at existed start at created_at.
     *
     * @return literal-string
     */
    public static function ofCalls(string $driver): string
    {
        $start = self::epochMilliseconds($driver, 'COALESCE(started_at, created_at)');

        return "COALESCE(MAX({$start} + COALESCE(latency_ms, 0)) - MIN({$start}), 0)";
    }

    /**
     * Build the milliseconds since the Unix epoch of a date expression, keeping its fraction.
     *
     * @param  literal-string  $expression
     * @return literal-string
     */
    public static function epochMilliseconds(string $driver, string $expression): string
    {
        return match ($driver) {
            'sqlite' => "((julianday({$expression}) - 2440587.5) * 86400000.0)",
            'pgsql' => "(EXTRACT(EPOCH FROM {$expression}) * 1000)",
            'sqlsrv' => "CAST(DATEDIFF_BIG(millisecond, '1970-01-01', {$expression}) AS FLOAT)",
            default => "(UNIX_TIMESTAMP({$expression}) * 1000)",
        };
    }
}

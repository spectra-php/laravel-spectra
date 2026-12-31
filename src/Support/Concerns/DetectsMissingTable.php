<?php

declare(strict_types=1);

namespace Spectra\Support\Concerns;

use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Spectra\Support\Value;

/**
 * Tells a table that is not there yet from any other database error, so an
 * app that updated Spectra but hasn't run its new migration keeps working.
 */
trait DetectsMissingTable
{
    /**
     * Determine if the query failed because its table is missing.
     *
     * Checked by error code, not message: Postgres quotes the failed SQL.
     */
    protected function isMissingTable(QueryException $e): bool
    {
        $code = Value::string($e->errorInfo[0] ?? $e->getCode());

        // MySQL, MariaDB and SQL Server use 42S02, Postgres 42P01; SQLite only says so in words.
        return in_array($code, ['42S02', '42P01'], strict: true)
            || Str::contains(Value::string($e->errorInfo[2] ?? ''), 'no such table');
    }
}

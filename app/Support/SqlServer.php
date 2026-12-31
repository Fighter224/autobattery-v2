<?php

namespace App\Support;

use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Processors\SqlServerProcessor;
use Illuminate\Database\SqlServerConnection;

/** SQL Server gives ids in capitals; every other system, and the API, uses small letters. Read them in small letters too, so ids match. */
final class SqlServer extends SqlServerConnection
{
    protected function getDefaultPostProcessor(): SqlServerProcessor
    {
        return new class extends SqlServerProcessor
        {
            public function processSelect(Builder $query, $results): array
            {
                foreach ($results as $row) {
                    foreach ($row as $column => $value) {
                        if (is_string($value) && strlen($value) === 36 && preg_match('/^[0-9A-F]{8}(-[0-9A-F]{4}){3}-[0-9A-F]{12}$/', $value)) {
                            is_array($row) ?: $row->$column = strtolower($value);
                        }
                    }
                }

                return $results;
            }
        };
    }
}

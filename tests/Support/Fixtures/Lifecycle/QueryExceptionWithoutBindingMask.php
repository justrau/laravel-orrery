<?php

namespace Justrau\Orrery\Tests\Support\Fixtures\Lifecycle;

use Illuminate\Support\Str;
use PDOException;
use Throwable;

/**
 * Isolated constructor-contract double for Laravel 12.69.0 and 12.76.0.
 * Both use these six parameters; CI exercises the actual Laravel 12 class.
 * https://github.com/laravel/framework/blob/v12.69.0/src/Illuminate/Database/QueryException.php
 */
class QueryExceptionWithoutBindingMask extends PDOException
{
    public function __construct(
        private string $connectionName,
        private string $sql,
        private array $bindings,
        Throwable $previous,
        private array $connectionDetails = [],
        public ?string $readWriteType = null,
    ) {
        parent::__construct('', 0, $previous);
        $details = isset($connectionDetails['database']) ? ', Database: '.$connectionDetails['database'] : '';
        $this->message = $previous->getMessage().' (Connection: '.$connectionName.$details.', SQL: '.Str::replaceArray('?', $bindings, $sql).')';
    }

    public function getConnectionName(): string
    {
        return $this->connectionName;
    }

    public function getSql(): string
    {
        return $this->sql;
    }

    public function getBindings(): array
    {
        return $this->bindings;
    }

    public function getConnectionDetails(): array
    {
        return $this->connectionDetails;
    }
}

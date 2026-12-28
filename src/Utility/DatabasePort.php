<?php

declare(strict_types=1);

namespace TYPO3\Installer\Utility;

/**
 * Port of the database server, the form may send none
 */
class DatabasePort
{
    public static function fromInput(mixed $port, string $driver): int
    {
        if (is_numeric($port)) {
            return (int)$port;
        }

        return $driver === 'pdo_pgsql' ? 5432 : 3306;
    }
}

<?php

declare(strict_types=1);

namespace TYPO3\Installer\Tests\Unit\Utility;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TYPO3\Installer\Utility\DatabasePort;

class DatabasePortTest extends TestCase
{
    /**
     * @return array<string, array{mixed, string, int}>
     */
    public static function portProvider(): array
    {
        return [
            'given port' => ['5433', 'pdo_pgsql', 5433],
            'PostgreSQL without port' => [null, 'pdo_pgsql', 5432],
            'PostgreSQL with empty port' => ['', 'pdo_pgsql', 5432],
            'MySQL without port' => [null, 'pdo_mysql', 3306],
            'mysqli with invalid port' => ['invalid', 'mysqli', 3306],
        ];
    }

    #[Test]
    #[DataProvider('portProvider')]
    public function missingPortIsTheDefaultOfTheDriver(mixed $port, string $driver, int $expected): void
    {
        self::assertSame($expected, DatabasePort::fromInput($port, $driver));
    }
}

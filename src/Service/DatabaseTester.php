<?php

declare(strict_types=1);

namespace TYPO3\Installer\Service;

/**
 * Service for testing database connections
 */
class DatabaseTester
{
    private const MYSQL_TABLE_COUNT = 'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()';

    /**
     * Test database connection
     *
     * @throws \RuntimeException
     */
    public function testConnection(
        string $driver,
        string $host,
        int $port,
        string $name,
        string $user,
        string $password
    ): void {
        try {
            // The server may only have one of the two MySQL extensions
            $tableCount = $driver === 'mysqli'
                ? $this->countTablesWithMysqli($host, $port, $name, $user, $password)
                : $this->countTablesWithPdo($driver, $this->buildDsn($driver, $host, $port, $name), $user, $password);
        } catch (\PDOException|\mysqli_sql_exception $e) {
            throw new \RuntimeException(
                sprintf('Database connection failed: %s', $e->getMessage()),
                0,
                $e
            );
        }

        // TYPO3 requires a fresh database
        if ($tableCount > 0) {
            throw new \RuntimeException(
                sprintf(
                    'The database is not empty (%d table%s found). Please select an empty database for TYPO3 installation.',
                    $tableCount,
                    $tableCount !== 1 ? 's' : ''
                )
            );
        }
    }

    private function countTablesWithMysqli(string $host, int $port, string $name, string $user, string $password): int
    {
        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        $result = (new \mysqli($host, $user, $password, $name, $port))->query(self::MYSQL_TABLE_COUNT);

        return $result instanceof \mysqli_result ? (int)($result->fetch_row()[0] ?? 0) : 0;
    }

    private function countTablesWithPdo(string $driver, string $dsn, string $user, string $password): int
    {
        // SQLite has no user and password
        $isSqlite = $driver === 'pdo_sqlite';
        $pdo = new \PDO($dsn, $isSqlite ? null : $user, $isSqlite ? null : $password, [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
        ]);
        $statement = $pdo->query(match ($driver) {
            'pdo_pgsql' => "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = 'public'",
            'pdo_sqlite' => "SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'",
            default => self::MYSQL_TABLE_COUNT,
        });
        if ($statement === false) {
            throw new \RuntimeException('Failed to query table count');
        }

        return (int)$statement->fetchColumn();
    }

    private function buildDsn(string $driver, string $host, int $port, string $name): string
    {
        return match ($driver) {
            'pdo_mysql' => sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $host, $port, $name),
            'pdo_pgsql' => sprintf('pgsql:host=%s;port=%d;dbname=%s', $host, $port, $name),
            'pdo_sqlite' => sprintf('sqlite:%s', $name),
            default => throw new \InvalidArgumentException(sprintf('Unsupported database driver: %s', $driver)),
        };
    }
}

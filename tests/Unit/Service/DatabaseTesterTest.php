<?php

declare(strict_types=1);

namespace TYPO3\Installer\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TYPO3\Installer\Service\DatabaseTester;

/**
 * Test case for DatabaseTester
 */
class DatabaseTesterTest extends TestCase
{
    private DatabaseTester $databaseTester;

    protected function setUp(): void
    {
        parent::setUp();
        $this->databaseTester = new DatabaseTester();
    }

    #[Test]
    #[DataProvider('dsnBuildingDataProvider')]
    public function buildDsnReturnsCorrectFormat(
        string $driver,
        string $host,
        int $port,
        string $name,
        string $expectedDsn
    ): void {
        // Use reflection to test private method
        $reflection = new \ReflectionClass($this->databaseTester);
        $method = $reflection->getMethod('buildDsn');

        $result = $method->invoke($this->databaseTester, $driver, $host, $port, $name);

        $this->assertSame($expectedDsn, $result);
    }

    /**
     * @return array<string, array{string, string, int, string, string}>
     */
    public static function dsnBuildingDataProvider(): array
    {
        return [
            'mysql default port' => [
                'pdo_mysql',
                'localhost',
                3306,
                'typo3',
                'mysql:host=localhost;port=3306;dbname=typo3;charset=utf8mb4',
            ],
            'mysql custom port' => [
                'pdo_mysql',
                '127.0.0.1',
                3307,
                'test_db',
                'mysql:host=127.0.0.1;port=3307;dbname=test_db;charset=utf8mb4',
            ],
            'postgresql default port' => [
                'pdo_pgsql',
                'localhost',
                5432,
                'typo3',
                'pgsql:host=localhost;port=5432;dbname=typo3',
            ],
            'postgresql custom port' => [
                'pdo_pgsql',
                'db.example.com',
                5433,
                'production',
                'pgsql:host=db.example.com;port=5433;dbname=production',
            ],
        ];
    }

    #[Test]
    public function buildDsnThrowsExceptionForUnsupportedDriver(): void
    {
        $reflection = new \ReflectionClass($this->databaseTester);
        $method = $reflection->getMethod('buildDsn');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported database driver: sqlite');

        $method->invoke($this->databaseTester, 'sqlite', 'localhost', 3306, 'test');
    }

    #[Test]
    public function testConnectionThrowsRuntimeExceptionOnFailure(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/Database connection failed:/');

        // Attempt to connect to a non-existent database server
        $this->databaseTester->testConnection(
            'pdo_mysql',
            'nonexistent.invalid.host',
            3306,
            'test_db',
            'user',
            'password'
        );
    }

    #[Test]
    public function testConnectionThrowsExceptionForInvalidCredentials(): void
    {
        // Skip if we can't test against a real MySQL server
        if (!getenv('TYPO3_TEST_DB_HOST')) {
            $this->markTestSkipped('No test database configured');
        }

        $this->expectException(\RuntimeException::class);

        $this->databaseTester->testConnection(
            'pdo_mysql',
            getenv('TYPO3_TEST_DB_HOST') ?: 'localhost',
            (int)(getenv('TYPO3_TEST_DB_PORT') ?: 3306),
            getenv('TYPO3_TEST_DB_NAME') ?: 'typo3',
            'invalid_user',
            'invalid_password'
        );
    }

    #[Test]
    public function mysqliIsTestedWithoutPdo(): void
    {
        try {
            // Nothing listens on this port
            $this->databaseTester->testConnection('mysqli', '127.0.0.1', 1, 'typo3', 'user', 'password');
            self::fail('The connection should not work');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Database connection failed:', $e->getMessage());
            self::assertInstanceOf(\mysqli_sql_exception::class, $e->getPrevious());
        }
    }

    #[Test]
    public function onlyEmptyDatabasesAreAccepted(): void
    {
        $file = (string)tempnam(sys_get_temp_dir(), 'database-tester');
        try {
            $this->databaseTester->testConnection('pdo_sqlite', '', 0, $file, '', '');
            (new \PDO('sqlite:' . $file))->exec('CREATE TABLE pages (uid INTEGER)');

            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('The database is not empty (1 table found)');
            $this->databaseTester->testConnection('pdo_sqlite', '', 0, $file, '', '');
        } finally {
            unlink($file);
        }
    }
}

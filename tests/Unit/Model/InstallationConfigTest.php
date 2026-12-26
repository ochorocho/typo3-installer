<?php

declare(strict_types=1);

namespace TYPO3\Installer\Tests\Unit\Model;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TYPO3\Installer\Model\AdminConfig;
use TYPO3\Installer\Model\DatabaseConfig;
use TYPO3\Installer\Model\InstallationConfig;
use TYPO3\Installer\Model\SiteConfig;

/**
 * Test case for InstallationConfig and related config classes
 */
class InstallationConfigTest extends TestCase
{
    #[Test]
    public function fromArrayCreatesValidInstallationConfig(): void
    {
        $data = [
            'database' => [
                'driver' => 'pdo_mysql',
                'host' => 'localhost',
                'port' => 3306,
                'name' => 'typo3_db',
                'user' => 'dbuser',
                'password' => 'dbpass',
            ],
            'admin' => [
                'username' => 'admin',
                'password' => 'AdminPass123!',
                'email' => 'admin@example.com',
            ],
            'site' => [
                'name' => 'My Site',
                'baseUrl' => 'https://example.com',
            ],
            'packages' => ['typo3/cms-core', 'typo3/cms-backend'],
            'typo3Version' => '13.4',
            'installPath' => '/var/www/typo3',
        ];

        $config = InstallationConfig::fromArray($data);

        $this->assertSame('pdo_mysql', $config->database->driver);
        $this->assertSame('localhost', $config->database->host);
        $this->assertSame(3306, $config->database->port);
        $this->assertSame('typo3_db', $config->database->name);
        $this->assertSame('dbuser', $config->database->user);
        $this->assertSame('dbpass', $config->database->password);

        $this->assertSame('admin', $config->admin->username);
        $this->assertSame('AdminPass123!', $config->admin->password);
        $this->assertSame('admin@example.com', $config->admin->email);

        $this->assertSame('My Site', $config->site->name);
        $this->assertSame('https://example.com', $config->site->baseUrl);

        $this->assertSame(['typo3/cms-core', 'typo3/cms-backend'], $config->packages);
        $this->assertSame('13.4', $config->typo3Version);
        $this->assertSame('/var/www/typo3', $config->installPath);
    }

    #[Test]
    public function fromArrayUsesDefaultsForMissingValues(): void
    {
        $config = InstallationConfig::fromArray([]);

        $this->assertSame('pdo_mysql', $config->database->driver);
        $this->assertSame('localhost', $config->database->host);
        $this->assertSame(3306, $config->database->port);
        $this->assertSame('', $config->database->name);
        $this->assertSame('', $config->database->user);
        $this->assertSame('', $config->database->password);

        $this->assertSame('admin', $config->admin->username);
        $this->assertSame('', $config->admin->password);
        $this->assertSame('', $config->admin->email);

        $this->assertSame('My TYPO3 Site', $config->site->name);
        $this->assertSame('', $config->site->baseUrl);

        $this->assertSame([], $config->packages);
        $this->assertSame('14.2', $config->typo3Version);
        $this->assertSame('typo3-test-install', $config->installPath);
    }

    #[Test]
    #[DataProvider('portParsingDataProvider')]
    public function databaseConfigParsesPortCorrectly(mixed $inputPort, int $expectedPort): void
    {
        $config = DatabaseConfig::fromArray([
            'port' => $inputPort,
        ]);

        $this->assertSame($expectedPort, $config->port);
    }

    /**
     * @return array<string, array{mixed, int}>
     */
    public static function portParsingDataProvider(): array
    {
        return [
            'integer port' => [3306, 3306],
            'string port' => ['3307', 3307],
            'float port' => [3308.5, 3308],
            'null port uses default' => [null, 3306],
            'empty string uses default' => ['', 3306],
            'non-numeric string uses default' => ['invalid', 3306],
        ];
    }

    #[Test]
    public function databaseConfigFromArrayHandlesInvalidTypes(): void
    {
        $config = DatabaseConfig::fromArray([
            'driver' => 123, // Invalid type, should use default
            'host' => ['array'], // Invalid type, should use default
            'name' => true, // Invalid type, should use default
        ]);

        $this->assertSame('pdo_mysql', $config->driver);
        $this->assertSame('localhost', $config->host);
        $this->assertSame('', $config->name);
    }

    #[Test]
    public function adminConfigFromArrayHandlesInvalidTypes(): void
    {
        $config = AdminConfig::fromArray([
            'username' => 123,
            'password' => ['array'],
            'email' => true,
        ]);

        $this->assertSame('admin', $config->username);
        $this->assertSame('', $config->password);
        $this->assertSame('', $config->email);
    }

    #[Test]
    public function siteConfigFromArrayHandlesInvalidTypes(): void
    {
        $config = SiteConfig::fromArray([
            'name' => 123,
            'baseUrl' => ['array'],
        ]);

        $this->assertSame('My TYPO3 Site', $config->name);
        $this->assertSame('', $config->baseUrl);
    }

    #[Test]
    public function installationConfigFromArrayHandlesInvalidTypo3Version(): void
    {
        $config = InstallationConfig::fromArray([
            'typo3Version' => 13.4, // Float instead of string
        ]);

        $this->assertSame('13.4', $config->typo3Version);
    }

    #[Test]
    public function installationConfigFromArrayHandlesInvalidInstallPath(): void
    {
        $config = InstallationConfig::fromArray([
            'installPath' => ['array'],
        ]);

        $this->assertSame('typo3-test-install', $config->installPath);
    }

    #[Test]
    public function configClassesAreImmutable(): void
    {
        $config = InstallationConfig::fromArray([
            'database' => ['host' => 'original'],
        ]);

        // Verify readonly properties via reflection
        $reflection = new \ReflectionClass($config);
        foreach ($reflection->getProperties() as $property) {
            $this->assertTrue(
                $property->isReadOnly(),
                sprintf('Property %s should be readonly', $property->getName())
            );
        }

        $this->assertTrue($config->database->host === 'original');
    }

    #[Test]
    public function fromArrayExtractsPhpBinary(): void
    {
        $config = InstallationConfig::fromArray([
            'phpBinary' => '/usr/bin/php8.3',
        ]);

        $this->assertSame('/usr/bin/php8.3', $config->phpBinary);
    }

    #[Test]
    public function fromArrayHandlesEmptyPhpBinary(): void
    {
        $config = InstallationConfig::fromArray([
            'phpBinary' => '',
        ]);

        $this->assertNull($config->phpBinary);
    }

    #[Test]
    public function fromArrayHandlesMissingPhpBinary(): void
    {
        $config = InstallationConfig::fromArray([]);

        $this->assertNull($config->phpBinary);
    }

    #[Test]
    public function fromArrayHandlesInvalidPhpBinaryType(): void
    {
        $config = InstallationConfig::fromArray([
            'phpBinary' => 123,
        ]);

        $this->assertNull($config->phpBinary);
    }
}

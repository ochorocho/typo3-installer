<?php

declare(strict_types=1);

namespace TYPO3\Installer\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use TYPO3\Installer\Api\InstallController;
use TYPO3\Installer\Model\InstallationConfig;
use TYPO3\Installer\Service\InstallationInfoService;
use TYPO3\Installer\Service\Typo3Installer;

/**
 * Runs the complete installation, only the PHP binary is replaced: tests/Unit/Fixtures/fake-php
 */
class Typo3InstallerTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = (string)realpath(sys_get_temp_dir()) . '/typo3-installer-' . bin2hex(random_bytes(6));
        mkdir($this->directory . '/state', recursive: true);
        mkdir($this->directory . '/public');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    /**
     * Without the check, this would empty the repository
     */
    #[Test]
    public function installationOutsideOfPharIsRefusedBeforeTheFirstStep(): void
    {
        $steps = [];
        try {
            (new Typo3Installer())->install(
                InstallationConfig::fromArray(['packages' => ['typo3/cms-core']]),
                static function (int $progress) use (&$steps): void {
                    $steps[] = $progress;
                    throw new \RuntimeException('Stop before anything is removed');
                }
            );
            self::fail('The installation was not refused');
        } catch (\LogicException) {
            self::assertSame([], $steps);
        }
    }

    #[Test]
    public function eachProgressBelongsToTheStepOfItsTask(): void
    {
        $steps = [];
        $this->install(progress: function (int $progress, string $task) use (&$steps): void {
            $steps[$task] = $this->getStep($progress);
        });

        self::assertSame([
            'Preparing installation directory' => 'prepare',
            'Initializing Composer project' => 'init',
            'Installing TYPO3 packages via Composer' => 'composer',
            'Setting up TYPO3' => 'setup',
            'Publishing assets' => 'assets',
            'Setting up extensions' => 'extensions',
            'Clearing caches' => 'cache',
            'Warming up caches' => 'warmup',
            'Installation complete!' => 'finalize',
        ], $steps);
    }

    #[Test]
    public function commandsRunInTheRightOrder(): void
    {
        $this->install();

        self::assertSame(
            ['init', 'require', 'setup', 'dump-autoload', 'asset:publish', 'extension:setup', 'cache:flush', 'cache:warmup'],
            array_column($this->getCalls(), 'command')
        );
    }

    #[Test]
    public function passwordsAreNotVisibleInTheProcessList(): void
    {
        $output = [];
        $this->install(['database' => ['password' => ' db secret '], 'admin' => ['password' => ' admin secret ']], output: $output);

        $setup = $this->getCall('setup');
        // Unchanged, spaces can be part of a password
        self::assertSame(['TYPO3_DB_PASSWORD' => ' db secret ', 'TYPO3_SETUP_ADMIN_PASSWORD' => ' admin secret '], [
            'TYPO3_DB_PASSWORD' => $setup['environment']['TYPO3_DB_PASSWORD'],
            'TYPO3_SETUP_ADMIN_PASSWORD' => $setup['environment']['TYPO3_SETUP_ADMIN_PASSWORD'],
        ]);
        foreach ($this->getCalls() as $call) {
            self::assertStringNotContainsString('secret', implode(' ', $call['arguments']));
        }
        self::assertStringNotContainsString('secret', implode("\n", $output));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function driverProvider(): array
    {
        return [
            'mysqli' => ['mysqli', 'mysqli'],
            'MySQL with PDO' => ['pdo_mysql', 'pdoMysql'],
            'PostgreSQL' => ['pdo_pgsql', 'postgres'],
        ];
    }

    #[Test]
    #[DataProvider('driverProvider')]
    public function databaseServerIsPassedToTheSetup(string $driver, string $expected): void
    {
        $this->install(['database' => ['driver' => $driver, 'host' => 'db', 'port' => 3307, 'name' => 'typo3', 'user' => 'user']]);

        $arguments = $this->getCall('setup')['arguments'];
        foreach (['--driver=' . $expected, '--host=db', '--port=3307', '--dbname=typo3', '--username=user'] as $argument) {
            self::assertContains($argument, $arguments);
        }
    }

    #[Test]
    public function sqliteNeedsNoServer(): void
    {
        $this->install(['database' => ['driver' => 'pdo_sqlite', 'host' => '', 'name' => '', 'user' => '']]);

        $setup = $this->getCall('setup');
        self::assertContains('--driver=sqlite', $setup['arguments']);
        self::assertStringNotContainsString('--host', implode(' ', $setup['arguments']));
        self::assertArrayNotHasKey('TYPO3_DB_PASSWORD', $setup['environment']);
    }

    #[Test]
    public function assetsAreCopiedBecauseHostsMayNotFollowLinks(): void
    {
        $this->install();

        self::assertFileExists($this->directory . '/public/_assets/package/style.css');
        self::assertFalse(is_link($this->directory . '/public/_assets/package'));
    }

    #[Test]
    public function failedCacheCommandDoesNotStopTheInstallation(): void
    {
        touch($this->directory . '/fail-cache-flush');
        $output = [];
        $this->install(output: $output);

        self::assertStringContainsString('[WARNING] TYPO3 command "cache:flush" failed: cache:flush is broken', implode("\n", $output));
        self::assertSame('cache:warmup', array_column($this->getCalls(), 'command')[7]);
    }

    #[Test]
    public function failedSetupStopsTheInstallation(): void
    {
        touch($this->directory . '/fail-setup');
        try {
            $this->install();
            self::fail('The installation did not stop');
        } catch (\RuntimeException $e) {
            self::assertSame('TYPO3 command "setup" failed: setup is broken', $e->getMessage());
            self::assertSame('setup', array_column($this->getCalls(), 'command')[2]);
            self::assertCount(3, $this->getCalls());
        }
    }

    #[Test]
    public function onlyFilesOfAnEarlierAttemptAreRemoved(): void
    {
        mkdir($this->directory . '/config');
        touch($this->directory . '/config/old.php');
        touch($this->directory . '/public/robots.txt');
        touch($this->directory . '/notes.txt');

        $this->install();

        self::assertFileDoesNotExist($this->directory . '/config/old.php');
        self::assertFileExists($this->directory . '/public/robots.txt');
        self::assertFileExists($this->directory . '/notes.txt');
    }

    /**
     * @param array<string, array<string, mixed>> $data Differences to a valid configuration
     * @param list<string> $output
     */
    private function install(array $data = [], ?callable $progress = null, array &$output = []): void
    {
        $infoService = $this->createStub(InstallationInfoService::class);
        $infoService->method('isRunningFromPhar')->willReturn(true);
        $infoService->method('getInstallDirectory')->willReturn($this->directory);
        $infoService->method('getWebDir')->willReturn('public');
        $infoService->method('getStateDirectory')->willReturn($this->directory . '/state');

        $config = array_replace_recursive([
            'packages' => ['typo3/cms-core'],
            'typo3Version' => '14.3',
            'database' => ['driver' => 'pdo_mysql', 'host' => 'db', 'name' => 'typo3', 'user' => 'db', 'password' => 'db'],
            'admin' => ['username' => 'admin', 'password' => 'Password.1', 'email' => 'admin@example.com'],
            'site' => ['name' => 'Site', 'baseUrl' => 'https://example.com'],
            'phpBinary' => dirname(__DIR__) . '/Fixtures/fake-php',
        ], $data);

        (new Typo3Installer(infoService: $infoService))->install(
            InstallationConfig::fromArray($config),
            $progress ?? static function (): void {},
            static function (string $line) use (&$output): void {
                $output[] = $line;
            }
        );
    }

    /**
     * The step that the frontend gets for a progress
     */
    private function getStep(int $progress): string
    {
        $statusFile = $this->directory . '/state/status.json';
        file_put_contents($statusFile, json_encode(['progress' => $progress], JSON_THROW_ON_ERROR));
        $response = (new InstallController(new Typo3Installer(), $statusFile))->getStatus(Request::create('/'));

        return json_decode((string)$response->getContent(), true, flags: JSON_THROW_ON_ERROR)['step'];
    }

    /**
     * @return list<array{script: string, command: string, arguments: list<string>, environment: array<string, string>}>
     */
    private function getCalls(): array
    {
        return array_map(
            static fn(string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR),
            file($this->directory . '/calls.jsonl', FILE_IGNORE_NEW_LINES) ?: []
        );
    }

    /**
     * @return array{script: string, command: string, arguments: list<string>, environment: array<string, string>}
     */
    private function getCall(string $command): array
    {
        return array_column($this->getCalls(), null, 'command')[$command];
    }
}

<?php

declare(strict_types=1);

namespace TYPO3\Installer\Tests\Unit\Api;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Process\Process;
use TYPO3\Installer\Api\InstallController;
use TYPO3\Installer\Model\InstallationConfig;
use TYPO3\Installer\Service\InstallationInfoService;
use TYPO3\Installer\Service\Typo3Installer;

class InstallControllerTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/installer-test-' . bin2hex(random_bytes(6));
        mkdir($this->directory . '/state', recursive: true);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    #[Test]
    public function getRequestIsRejected(): void
    {
        $response = $this->createController()->install(Request::create('/', 'GET'));

        self::assertSame(405, $response->getStatusCode());
    }

    #[Test]
    public function requestFromOtherOriginIsRejected(): void
    {
        $response = $this->install($this->createController(), origin: 'https://attacker.example');

        self::assertSame(403, $response->getStatusCode());
    }

    #[Test]
    public function missingPackagesAreRejectedBeforeAnythingIsRemoved(): void
    {
        $response = $this->install($this->createController(), '{}');

        self::assertSame(400, $response->getStatusCode());
    }

    #[Test]
    public function installationOutsideOfPharIsRefused(): void
    {
        $response = $this->install($this->createController(isPhar: false));

        self::assertSame(409, $response->getStatusCode());
        self::assertStringContainsString('source code', (string)$response->getContent());
    }

    #[Test]
    public function existingInstallationIsRefused(): void
    {
        $response = $this->install($this->createController(hasInstallation: true));

        self::assertSame(409, $response->getStatusCode());
        self::assertStringContainsString('already installed', (string)$response->getContent());
    }

    #[Test]
    public function finishedInstallationIsRefused(): void
    {
        $this->writeStatus(['progress' => 100, 'completed' => true]);

        $response = $this->install($this->createController(hasInstallation: true));

        self::assertStringContainsString('already installed', (string)$response->getContent());
    }

    #[Test]
    public function failedInstallationCanBeRepeated(): void
    {
        $this->writeStatus(['progress' => 0, 'completed' => false, 'error' => ['message' => 'Failed']]);
        $lock = $this->lock();

        $response = $this->install($this->createController(hasInstallation: true));
        fclose($lock);

        // Reaching the lock check means that the existing files didn't stop it
        self::assertStringContainsString('already running', (string)$response->getContent());
    }

    #[Test]
    public function secondInstallationIsRefusedWhileOneIsRunning(): void
    {
        $lock = $this->lock();

        $response = $this->install($this->createController());
        fclose($lock);

        self::assertSame(409, $response->getStatusCode());
        self::assertStringContainsString('already running', (string)$response->getContent());
    }

    #[Test]
    public function statusReportsStepAndRunningInstallation(): void
    {
        $this->writeStatus(['progress' => 20, 'completed' => false]);
        $lock = $this->lock();

        $running = $this->getStatus();
        fclose($lock);

        self::assertSame('composer', $running['step']);
        self::assertTrue($running['running']);
        self::assertFalse($this->getStatus()['running']);
    }

    #[Test]
    public function statusHasDefaultsIfFileIsMissingOrInvalid(): void
    {
        self::assertSame(0, $this->getStatus()['progress']);

        file_put_contents($this->directory . '/state/status.json', '{"progress": 2');

        self::assertSame(0, $this->getStatus()['progress']);
    }

    #[Test]
    public function installerAndStateAreDeletedAfterFinishedInstallation(): void
    {
        $installerFile = $this->createInstallerFile();
        $this->writeStatus(['progress' => 100, 'completed' => true]);

        $response = $this->deleteInstaller($installerFile);

        self::assertSame(200, $response->getStatusCode());
        self::assertFileDoesNotExist($installerFile);
        self::assertFileDoesNotExist($this->directory . '/state');
    }

    #[Test]
    public function installerIsKeptWithoutFinishedInstallation(): void
    {
        $installerFile = $this->createInstallerFile();
        self::assertSame(409, $this->deleteInstaller($installerFile)->getStatusCode());

        $this->writeStatus(['progress' => 50, 'completed' => false]);
        self::assertSame(409, $this->deleteInstaller($installerFile)->getStatusCode());

        self::assertFileExists($installerFile);
    }

    #[Test]
    public function installerIsNotDeletedByOtherWebsites(): void
    {
        $installerFile = $this->createInstallerFile();
        $this->writeStatus(['progress' => 100, 'completed' => true]);

        self::assertSame(403, $this->deleteInstaller($installerFile, 'https://attacker.example')->getStatusCode());
        self::assertFileExists($installerFile);
    }

    #[Test]
    public function stateIsKeptIfInstallerCannotBeDeleted(): void
    {
        $this->writeStatus(['progress' => 100, 'completed' => true]);

        $response = $this->deleteInstaller($this->directory . '/missing.php');

        self::assertSame(500, $response->getStatusCode());
        self::assertStringContainsString('missing.php', (string)$response->getContent());
        self::assertFileExists($this->directory . '/state/status.json');
    }

    #[Test]
    public function finishedInstallationIsStoredWithoutLog(): void
    {
        $this->runInstallation(static function (InstallationConfig $config, callable $progress, callable $output): void {
            $progress(50, 'Setting up TYPO3');
            $output('Output of Composer');
        });

        $status = $this->getStatus();
        self::assertSame([100, true, null, '/typo3/'], [$status['progress'], $status['completed'], $status['error'], $status['backendUrl']]);
        self::assertSame('', file_get_contents($this->directory . '/state/log.txt'));
    }

    #[Test]
    public function failedInstallationKeepsTheLogAndHidesTheStackTrace(): void
    {
        $errorLog = $this->directory . '/php-error.log';
        $previous = ini_set('error_log', $errorLog);
        try {
            $this->runInstallation(static function (InstallationConfig $config, callable $progress, callable $output): void {
                $progress(20, 'Installing TYPO3 packages via Composer');
                $output('Output of Composer');
                throw new \RuntimeException('Composer command failed');
            });
        } finally {
            ini_set('error_log', (string)$previous);
        }

        $status = $this->getStatus();
        self::assertFalse($status['completed']);
        self::assertSame(['message' => 'Composer command failed', 'details' => __FILE__], $status['error']);
        self::assertSame("Output of Composer\n", file_get_contents($this->directory . '/state/log.txt'));
        self::assertStringContainsString('#0 ', (string)file_get_contents($errorLog));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function backendUrlProvider(): array
    {
        return [
            'docroot' => ['/typo3-installer.php', '/typo3/'],
            'subdirectory' => ['/sites/new/typo3-installer.php', '/sites/new/typo3/'],
            'path after the file' => ['/new/typo3-installer.phar/api/install', '/new/typo3/'],
            'other host' => ['//attacker.example/typo3-installer.php', '/typo3/'],
            'other scheme' => ['javascript:alert(1)/typo3-installer.php', '/typo3/'],
            'line break' => ["/new\r\nLocation/typo3-installer.php", '/typo3/'],
        ];
    }

    #[Test]
    #[DataProvider('backendUrlProvider')]
    public function backendUrlStaysOnTheSite(string $documentUri, string $expected): void
    {
        $this->runInstallation(static function (): void {}, $documentUri);

        self::assertSame($expected, $this->getStatus()['backendUrl']);
    }

    #[Test]
    public function streamSendsTheOutputBeforeTheResult(): void
    {
        file_put_contents($this->directory . '/state/log.txt', "First line\n\nLast line\n");
        $this->writeStatus(['progress' => 100, 'currentTask' => 'Done', 'completed' => true, 'error' => null, 'backendUrl' => '/typo3/']);

        $events = $this->readStream();

        self::assertSame(['output', 'output', 'start', 'step', 'progress', 'complete'], array_column($events, 0));
        self::assertSame(['First line', 'Last line'], [$events[0][1]['line'], $events[1][1]['line']]);
        self::assertSame('finalize', $events[3][1]['step']);
        self::assertSame('/typo3/', $events[5][1]['backendUrl']);
    }

    #[Test]
    public function streamEndsWithTheErrorOfTheInstallation(): void
    {
        $this->writeStatus(['progress' => 0, 'completed' => false, 'error' => ['message' => 'Composer command failed', 'details' => 'File']]);

        $events = $this->readStream();

        self::assertSame(['error', ['message' => 'Composer command failed', 'details' => 'File']], end($events));
    }

    #[Test]
    public function streamNeedsAnInstallation(): void
    {
        $events = $this->readStream();

        self::assertCount(1, $events);
        self::assertSame('No installation in progress', $events[0][1]['message']);
    }

    /**
     * In its own process, because the stream closes all output buffers
     *
     * @return list<array{string, array<string, mixed>}> Name and data of the events
     */
    private function readStream(): array
    {
        $script = $this->directory . '/stream.php';
        file_put_contents($script, sprintf(
            '<?php require %s; (new %s(null, %s, %s, null, 0))->installStream(new %s())->sendContent();',
            var_export(dirname(__DIR__, 3) . '/vendor/autoload.php', true),
            InstallController::class,
            var_export($this->directory . '/state/status.json', true),
            var_export($this->directory . '/state/log.txt', true),
            Request::class
        ));
        $process = new Process([PHP_BINARY, $script], timeout: 10);
        $process->mustRun();
        preg_match_all('/^event: (.+)\ndata: (.+)$/m', $process->getOutput(), $matches, PREG_SET_ORDER);

        return array_map(
            static fn(array $match): array => [$match[1], json_decode($match[2], true, flags: JSON_THROW_ON_ERROR)],
            $matches
        );
    }

    private function runInstallation(callable $installation, string $documentUri = '/typo3-installer.php'): void
    {
        $infoService = $this->createStub(InstallationInfoService::class);
        $infoService->method('isRunningFromPhar')->willReturn(true);
        $installer = $this->createMock(Typo3Installer::class);
        $installer->expects(self::once())->method('install')->willReturnCallback($installation);
        $controller = new InstallController($installer, $this->directory . '/state/status.json', $this->directory . '/state/log.txt', $infoService);

        // The controller sends the response itself and closes one output buffer
        $this->expectOutputRegex('/Installation started/');
        ob_start();
        $server = $_SERVER;
        $_SERVER['DOCUMENT_URI'] = $documentUri;
        try {
            self::assertSame(200, $this->install($controller)->getStatusCode());
        } finally {
            $_SERVER = $server;
        }
    }

    private function createInstallerFile(): string
    {
        $file = $this->directory . '/typo3-installer.php';
        file_put_contents($file, '');

        return $file;
    }

    private function deleteInstaller(string $installerFile, string $origin = 'http://localhost'): JsonResponse
    {
        $infoService = $this->createStub(InstallationInfoService::class);
        $infoService->method('getPharPath')->willReturn($installerFile);
        $controller = new InstallController(
            $this->createStub(Typo3Installer::class),
            $this->directory . '/state/status.json',
            $this->directory . '/state/log.txt',
            $infoService
        );

        return $controller->deleteInstaller(Request::create('/', 'POST', server: ['HTTP_ORIGIN' => $origin]));
    }

    private function createController(bool $isPhar = true, bool $hasInstallation = false): InstallController
    {
        $infoService = $this->createStub(InstallationInfoService::class);
        $infoService->method('isRunningFromPhar')->willReturn($isPhar);
        $infoService->method('hasExistingInstallation')->willReturn($hasInstallation);
        $infoService->method('getInstallDirectory')->willReturn($this->directory);

        // None of these tests may start an installation
        $installer = $this->createMock(Typo3Installer::class);
        $installer->expects(self::never())->method('install');

        return new InstallController($installer, $this->directory . '/state/status.json', $this->directory . '/state/log.txt', $infoService);
    }

    private function install(
        InstallController $controller,
        string $body = '{"packages": ["typo3/cms-core"]}',
        string $origin = 'http://localhost'
    ): JsonResponse {
        return $controller->install(Request::create('/', 'POST', server: ['HTTP_ORIGIN' => $origin], content: $body));
    }

    /**
     * @return array<string, mixed>
     */
    private function getStatus(): array
    {
        $response = $this->createController()->getStatus(Request::create('/'));

        return json_decode((string)$response->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, mixed> $status
     */
    private function writeStatus(array $status): void
    {
        file_put_contents($this->directory . '/state/status.json', json_encode($status, JSON_THROW_ON_ERROR));
    }

    /**
     * @return resource
     */
    private function lock()
    {
        $handle = fopen($this->directory . '/state/install.lock', 'c');
        self::assertIsResource($handle);
        self::assertTrue(flock($handle, LOCK_EX | LOCK_NB));

        return $handle;
    }
}

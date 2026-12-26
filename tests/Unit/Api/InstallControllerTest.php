<?php

declare(strict_types=1);

namespace TYPO3\Installer\Tests\Unit\Api;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use TYPO3\Installer\Api\InstallController;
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

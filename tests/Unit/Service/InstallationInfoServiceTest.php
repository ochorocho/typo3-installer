<?php

declare(strict_types=1);

namespace TYPO3\Installer\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use TYPO3\Installer\Service\InstallationInfoService;

class InstallationInfoServiceTest extends TestCase
{
    private string $root;
    private InstallationInfoService $service;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/installation-info-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/htdocs', recursive: true);
        $this->service = $this->createPartialMock(InstallationInfoService::class, ['getPharDirectory']);
        $this->service->method('getPharDirectory')->willReturn($this->root . '/htdocs');
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    #[Test]
    public function projectIsTheParentOfTheDocroot(): void
    {
        self::assertSame($this->root, $this->service->getInstallDirectory());
        self::assertSame('htdocs', $this->service->getWebDir());
    }

    #[Test]
    public function stateIsOutsideOfTheDocrootAndPrivate(): void
    {
        $directory = $this->service->getStateDirectory();

        self::assertSame($this->root . '/.installer-state', $directory);
        self::assertSame('0700', substr(sprintf('%o', fileperms($directory)), -4));
        self::assertSame(['.', '..'], scandir($directory));
    }

    #[Test]
    public function docrootIsOnlyUsedIfTheProjectIsNotWritable(): void
    {
        // A file with this name prevents the directory, also for root
        touch($this->root . '/.installer-state');

        self::assertSame($this->root . '/htdocs/.installer-state', $this->service->getStateDirectory());
    }

    #[Test]
    public function missingWritePermissionsAreAnError(): void
    {
        touch($this->root . '/.installer-state');
        touch($this->root . '/htdocs/.installer-state');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage($this->root . '/.installer-state, ' . $this->root . '/htdocs/.installer-state');
        $this->service->getStateDirectory();
    }

    #[Test]
    public function existingInstallationIsRecognizedByItsSettings(): void
    {
        self::assertFalse($this->service->hasExistingInstallation());
        self::assertSame(['valid' => true, 'warnings' => []], $this->service->validateInstallLocation());

        mkdir($this->root . '/config/system', recursive: true);
        touch($this->root . '/config/system/settings.php');

        self::assertTrue($this->service->hasExistingInstallation());
        self::assertCount(1, $this->service->validateInstallLocation()['warnings']);
    }
}

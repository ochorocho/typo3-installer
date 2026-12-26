<?php

declare(strict_types=1);

namespace TYPO3\Installer\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use TYPO3\Installer\Service\ComposerProject;
use TYPO3\Installer\Service\InstallationInfoService;
use TYPO3\Installer\Service\PhpScriptRunner;

class ComposerProjectTest extends TestCase
{
    private string $directory;
    private PhpScriptRunner&MockObject $runner;
    private ComposerProject $project;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/composer-project-' . bin2hex(random_bytes(6));
        mkdir($this->directory . '/state/composer-home', recursive: true);

        $infoService = $this->createStub(InstallationInfoService::class);
        $infoService->method('getStateDirectory')->willReturn($this->directory . '/state');
        $infoService->method('getWebDir')->willReturn('htdocs');
        $this->runner = $this->createMock(PhpScriptRunner::class);
        $this->project = new ComposerProject($this->runner, $infoService, $this->directory);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->directory);
    }

    #[Test]
    public function projectUsesTheDirectoryOfTheInstallerAsWebDir(): void
    {
        $this->runner->expects(self::once())->method('run')->willReturnCallback(
            function (string $script, array $arguments): void {
                self::assertContains('--author=admin <admin@example.com>', $arguments);
                file_put_contents($this->directory . '/composer.json', '{"name": "typo3/site", "require": []}');
            }
        );

        $this->project->create('admin', 'admin@example.com');

        $json = (string)file_get_contents($this->directory . '/composer.json');
        self::assertStringContainsString('"require": {}', $json);
        self::assertSame('htdocs', json_decode($json, true)['extra']['typo3/cms']['web-dir']);
    }

    #[Test]
    public function packageManagerIsAlwaysRequiredWithoutVersion(): void
    {
        $this->runner->expects(self::once())->method('run')->with(
            self::stringEndsWith('composer.phar'),
            ['require', '--no-interaction', '--prefer-dist', 'typo3/cms-core:^14.3', 'ochorocho/package-manager'],
            self::callback(fn(array $environment): bool => $environment['COMPOSER_HOME'] === $this->directory . '/state/composer-home')
        );

        $this->project->requirePackages(['typo3/cms-core'], '14.3');
    }

    #[Test]
    public function composerIsRemoved(): void
    {
        $this->project->removeComposer();

        self::assertDirectoryDoesNotExist($this->directory . '/state/composer-home');
    }
}

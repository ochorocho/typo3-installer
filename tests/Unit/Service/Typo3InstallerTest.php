<?php

declare(strict_types=1);

namespace TYPO3\Installer\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TYPO3\Installer\Model\InstallationConfig;
use TYPO3\Installer\Service\Typo3Installer;

class Typo3InstallerTest extends TestCase
{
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
}

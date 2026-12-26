<?php

declare(strict_types=1);

namespace TYPO3\Installer\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TYPO3\Installer\Service\PackagistClient;
use TYPO3\Installer\Service\PlatformRequirements;

class PlatformRequirementsTest extends TestCase
{
    #[Test]
    public function supportedPlatformPasses(): void
    {
        $result = $this->validate(['php' => '>=8.2', 'ext-json' => '*']);

        self::assertTrue($result['passed']);
        self::assertSame('passed', $this->getStatus($result, 'PHP Version'));
        self::assertSame('passed', $this->getStatus($result, 'PHP Extension: json'));
    }

    #[Test]
    public function unsupportedPhpVersionFails(): void
    {
        $result = $this->validate(['php' => '^99.0']);

        self::assertFalse($result['passed']);
        self::assertSame('failed', $this->getStatus($result, 'PHP Version'));
    }

    #[Test]
    public function missingExtensionFailsOnlyIfRequired(): void
    {
        $result = $this->validate(['ext-missing' => '*']);
        self::assertFalse($result['passed']);
        self::assertSame('failed', $this->getStatus($result, 'PHP Extension: missing'));

        $result = $this->validate([], ['ext-missing' => 'For speed']);
        self::assertTrue($result['passed']);
        self::assertSame('warning', $this->getStatus($result, 'PHP Extension: missing'));
    }

    /**
     * @param array<string, string> $require
     * @param array<string, string> $suggest
     * @return array{passed: bool, requirements: array<array{title: string, description: string, status: string}>}
     */
    private function validate(array $require, array $suggest = []): array
    {
        $packagist = $this->createStub(PackagistClient::class);
        $packagist->method('getVersions')->willReturn([
            'dev-main' => ['require' => ['php' => '^99.0']],
            'v14.3.0' => ['require' => ['typo3/cms-core' => '14.3.0'] + $require, 'suggest' => $suggest],
        ]);

        return (new PlatformRequirements($packagist))->validate(['typo3/cms-form'], '14.3');
    }

    /**
     * @param array{requirements: array<array{title: string, description: string, status: string}>} $result
     */
    private function getStatus(array $result, string $title): ?string
    {
        return array_column($result['requirements'], 'status', 'title')[$title] ?? null;
    }
}

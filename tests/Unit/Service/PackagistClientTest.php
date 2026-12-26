<?php

declare(strict_types=1);

namespace TYPO3\Installer\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TYPO3\Installer\Service\HttpClient;
use TYPO3\Installer\Service\PackagistClient;
use TYPO3\Installer\Service\PlatformRequirements;

class PackagistClientTest extends TestCase
{
    #[Test]
    public function minifiedVersionsAreCompleted(): void
    {
        $versions = $this->createClient([
            ['version' => 'v14.3.1', 'require' => ['php' => '^8.2'], 'suggest' => ['ext-intl' => 'Sorting']],
            ['version' => 'v14.3.0'],
            ['version' => 'v14.2.0', 'suggest' => '__unset'],
        ])->getVersions('typo3/cms-core');

        self::assertSame(['php' => '^8.2'], $versions['v14.3.0']['require']);
        self::assertSame(['ext-intl' => 'Sorting'], $versions['v14.3.0']['suggest']);
        self::assertSame(['php' => '^8.2'], $versions['v14.2.0']['require']);
        self::assertArrayNotHasKey('suggest', $versions['v14.2.0']);
    }

    #[Test]
    public function requirementsOfTheCoreMatchTheSelectedVersion(): void
    {
        $packagist = $this->createClient([
            ['version' => 'v15.0.0', 'require' => ['php' => '^99.0']],
            ['version' => 'v14.3.0', 'require' => ['php' => '>=8.2']],
        ]);

        $result = (new PlatformRequirements($packagist))->validate(['typo3/cms-core'], '14.3');

        self::assertStringContainsString('>=8.2', $result['requirements'][0]['description']);
    }

    #[Test]
    public function unavailablePackageHasNoVersions(): void
    {
        $httpClient = $this->createStub(HttpClient::class);
        $httpClient->method('getJson')->willReturn(null);

        self::assertSame([], (new PackagistClient($httpClient))->getVersions('typo3/cms-core'));
        self::assertSame([], (new PackagistClient($httpClient))->search('typo3/cms-'));
    }

    /**
     * @param list<array<string, mixed>> $entries
     */
    private function createClient(array $entries): PackagistClient
    {
        $httpClient = $this->createStub(HttpClient::class);
        $httpClient->method('getJson')->willReturn(['packages' => ['typo3/cms-core' => $entries]]);

        return new PackagistClient($httpClient);
    }
}

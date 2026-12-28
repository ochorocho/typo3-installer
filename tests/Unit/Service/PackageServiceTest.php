<?php

declare(strict_types=1);

namespace TYPO3\Installer\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TYPO3\Installer\Service\PackageService;
use TYPO3\Installer\Service\PackagistClient;

class PackageServiceTest extends TestCase
{
    #[Test]
    public function newestVersionOfEachMajorIsOffered(): void
    {
        $service = $this->createService(['typo3/cms-core' => [
            'dev-main' => [],
            'v15.0.0' => [],
            'v14.10.1' => [],
            'v14.10.0' => [],
            'v14.9.5' => [],
            'v14.11.0-RC1' => [],
            '14.2.0' => [],
        ]]);

        self::assertSame(
            [['version' => '15.0', 'latest' => 'v15.0.0'], ['version' => '14.10', 'latest' => 'v14.10.1']],
            $service->getAvailableTypo3Versions()
        );
    }

    #[Test]
    public function unsupportedVersionsAreNotOffered(): void
    {
        $service = $this->createService(['typo3/cms-core' => ['v14.2.0' => [], 'v14.1.9' => [], 'v13.4.20' => []]]);

        self::assertSame([['version' => '14.2', 'latest' => 'v14.2.0']], $service->getAvailableTypo3Versions());
    }

    #[Test]
    public function minimumVersionIsOfferedWithoutPackagist(): void
    {
        self::assertSame(
            [PackageService::MIN_TYPO3_VERSION],
            array_column($this->createService([])->getAvailableTypo3Versions(), 'version')
        );
    }

    #[Test]
    public function onlyCompatiblePackagesAreOffered(): void
    {
        $service = $this->createService([
            'typo3/cms-form' => ['v14.3.0' => ['require' => ['typo3/cms-core' => '14.3.0']]],
            'typo3/cms-old' => ['v13.4.0' => ['require' => ['typo3/cms-core' => '^13.4']]],
            'typo3/cms-unreleased' => ['dev-main' => ['require' => ['typo3/cms-core' => '^14.3']]],
            // Replaced by the package manager
            'typo3/cms-extensionmanager' => ['v14.3.0' => ['require' => ['typo3/cms-core' => '14.3.0']]],
            'typo3/coding-standards' => ['v1.0.0' => ['require' => ['typo3/cms-core' => '^14.3']]],
        ]);

        $optional = array_diff(array_keys($service->getAvailablePackages('14.3')), $service->getRequiredPackages());

        self::assertSame(['typo3/cms-form'], array_values($optional));
    }

    #[Test]
    public function requiredPackagesAreAlwaysAvailableAndListedFirst(): void
    {
        $service = $this->createService([
            'typo3/cms-adminpanel' => ['v14.3.0' => ['require' => ['typo3/cms-core' => '14.3.0']]],
        ]);

        $packages = $service->getAvailablePackages('14.3');

        self::assertSame([], array_diff($service->getRequiredPackages(), array_keys($packages)));
        self::assertSame('typo3/cms-adminpanel', array_key_last($packages));
    }

    #[Test]
    public function requiredPackagesAreAvailableIfTheSearchFails(): void
    {
        $packagist = $this->createStub(PackagistClient::class);
        $packagist->method('search')->willThrowException(new \RuntimeException('No connection'));
        $service = new PackageService($packagist);

        self::assertSame($service->getRequiredPackages(), array_keys($service->getAvailablePackages('14.3')));
    }

    #[Test]
    public function selectionNeedsAllRequiredAndOnlyKnownPackages(): void
    {
        $service = $this->createService([]);
        $required = $service->getRequiredPackages();

        self::assertTrue($service->validatePackageSelection($required, '14.3')['valid']);
        self::assertSame(
            ['Required package "typo3/cms-core" must be selected', 'Unknown package "vendor/unknown"'],
            $service->validatePackageSelection([...array_diff($required, ['typo3/cms-core']), 'vendor/unknown'], '14.3')['errors']
        );
    }

    #[Test]
    public function recommendedPackagesAreNotExcluded(): void
    {
        $service = new PackageService($this->createStub(PackagistClient::class));

        self::assertNotContains('typo3/cms-extensionmanager', [...$service->getRecommendedPackages(), ...$service->getRequiredPackages()]);
    }

    /**
     * @param array<string, array<string, array<mixed>>> $packages Versions by package name
     */
    private function createService(array $packages): PackageService
    {
        $packagist = $this->createStub(PackagistClient::class);
        $packagist->method('getVersions')->willReturnCallback(static fn(string $name): array => $packages[$name] ?? []);
        $packagist->method('search')->willReturn(array_map(
            static fn(string $name): array => ['name' => $name, 'description' => 'Description'],
            array_keys($packages)
        ));

        return new PackageService($packagist);
    }
}

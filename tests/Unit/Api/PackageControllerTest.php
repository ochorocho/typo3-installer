<?php

declare(strict_types=1);

namespace TYPO3\Installer\Tests\Unit\Api;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use TYPO3\Installer\Api\PackageController;
use TYPO3\Installer\Service\PackageService;
use TYPO3\Installer\Service\PlatformRequirements;

class PackageControllerTest extends TestCase
{
    #[Test]
    public function requirementsAreCheckedForTheSelectedVersion(): void
    {
        $packageService = $this->createStub(PackageService::class);
        $packageService->method('validatePackageSelection')->willReturn(['valid' => true, 'errors' => []]);
        $platformRequirements = $this->createMock(PlatformRequirements::class);
        $platformRequirements->expects(self::once())
            ->method('validate')
            ->with(['typo3/cms-core'], '14.3')
            ->willReturn(['passed' => true, 'requirements' => []]);

        $response = (new PackageController($packageService, $platformRequirements))->validateRequirements(Request::create(
            '/',
            'POST',
            server: ['HTTP_ORIGIN' => 'http://localhost'],
            content: '{"packages": ["typo3/cms-core"], "typo3Version": "14.3"}'
        ));

        self::assertSame(200, $response->getStatusCode());
    }
}

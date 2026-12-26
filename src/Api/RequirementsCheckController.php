<?php

declare(strict_types=1);

namespace TYPO3\Installer\Api;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use TYPO3\Installer\Service\PackageService;
use TYPO3\Installer\Service\PlatformRequirements;

/**
 * Checks the system requirements for the default packages
 */
class RequirementsCheckController extends AbstractController
{
    public function __construct(
        private readonly PackageService $packageService = new PackageService(),
        private readonly PlatformRequirements $platformRequirements = new PlatformRequirements()
    ) {}

    public function check(Request $request): JsonResponse
    {
        $packages = [...$this->packageService->getRequiredPackages(), ...$this->packageService->getRecommendedPackages()];
        $requirements = $this->platformRequirements->validate($packages)['requirements'];
        $requirements[] = $this->platformRequirements->checkFilePermissions();

        return $this->successResponse(['requirements' => $requirements]);
    }
}

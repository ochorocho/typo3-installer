<?php

declare(strict_types=1);

namespace TYPO3\Installer\Service;

use Composer\Semver\Semver;
use TYPO3\Installer\Utility\ByteConverter;

/**
 * Checks if the server meets the requirements of the selected packages
 */
class PlatformRequirements
{
    /**
     * Minimum required memory in bytes (256MB)
     */
    private const MIN_MEMORY_BYTES = 256 * 1024 * 1024;

    public function __construct(
        private readonly PackagistClient $packagist = new PackagistClient(),
        private readonly InstallationInfoService $infoService = new InstallationInfoService()
    ) {}

    /**
     * Get the current PHP version and extensions
     *
     * @return array{php: string, extensions: array<string, string>}
     */
    private function getPlatformInfo(): array
    {
        $extensions = [];

        // Get loaded extensions
        foreach (get_loaded_extensions() as $ext) {
            $version = phpversion($ext);
            $extensions[strtolower($ext)] = $version !== false ? $version : '0.0.0';
        }

        return [
            'php' => PHP_VERSION,
            'extensions' => $extensions,
        ];
    }

    /**
     * Validate platform requirements for selected packages
     *
     * Dynamically fetches requirements from Packagist based on the selected packages.
     *
     * @param array<string> $packages List of package names to validate
     * @return array{passed: bool, requirements: array<array{title: string, description: string, status: string}>}
     */
    public function validate(array $packages, string $typo3Version = PackageService::MIN_TYPO3_VERSION): array
    {
        $platform = $this->getPlatformInfo();
        $requirements = [];
        $allPassed = true;

        // Aggregate requirements from all selected packages
        $aggregated = $this->aggregatePackageRequirements($packages, $typo3Version);

        // Check PHP version against aggregated constraint
        $phpRequirement = $this->checkPhpVersion($platform['php'], $aggregated['php']);
        $requirements[] = $phpRequirement;
        if ($phpRequirement['status'] === 'failed') {
            $allPassed = false;
        }

        // Check required extensions (from packages)
        foreach ($aggregated['required'] as $ext => $sourcePackages) {
            $extRequirement = $this->checkExtensionDynamic(
                $ext,
                $sourcePackages,
                $platform['extensions'],
                true
            );
            $requirements[] = $extRequirement;
            if ($extRequirement['status'] === 'failed') {
                $allPassed = false;
            }
        }

        // Check suggested extensions (from packages)
        foreach ($aggregated['suggested'] as $ext => $sourcePackages) {
            $extRequirement = $this->checkExtensionDynamic(
                $ext,
                $sourcePackages,
                $platform['extensions'],
                false
            );
            $requirements[] = $extRequirement;
            // Warnings don't fail the check
        }

        // Check memory limit (static, not package-dependent)
        $memoryRequirement = $this->checkMemoryLimit();
        $requirements[] = $memoryRequirement;
        if ($memoryRequirement['status'] === 'failed') {
            $allPassed = false;
        }

        return [
            'passed' => $allPassed,
            'requirements' => $requirements,
        ];
    }

    /**
     * Normalize PHP version for semver comparison
     *
     * PHP versions may include custom suffixes (e.g., "8.4.16-nmm1" for NMM hosting)
     * which semver treats as pre-release identifiers. This strips suffixes to get
     * a clean major.minor.patch version.
     */
    private function normalizePhpVersion(string $version): string
    {
        if (preg_match('/^(\d+\.\d+\.\d+)/', $version, $matches)) {
            return $matches[1];
        }
        return $version;
    }

    /**
     * Check PHP version requirement
     *
     * @return array{title: string, description: string, status: string}
     */
    private function checkPhpVersion(string $currentVersion, string $constraint): array
    {
        $normalizedVersion = $this->normalizePhpVersion($currentVersion);
        $satisfies = Semver::satisfies($normalizedVersion, $constraint);

        return [
            'title' => 'PHP Version',
            'description' => sprintf(
                'Required: %s (Current: %s)',
                $constraint,
                $currentVersion  // Show original version in description
            ),
            'status' => $satisfies ? 'passed' : 'failed',
        ];
    }

    /**
     * Check extension with dynamic source information from packages
     *
     * @param array<string> $sourcePackages Packages that require/suggest this extension
     * @param array<string, string> $loadedExtensions
     * @return array{title: string, description: string, status: string, packages: array<string>}
     */
    private function checkExtensionDynamic(
        string $extension,
        array $sourcePackages,
        array $loadedExtensions,
        bool $required
    ): array {
        $isLoaded = isset($loadedExtensions[$extension]) || extension_loaded($extension);

        $status = 'passed';
        if (!$isLoaded) {
            $status = $required ? 'failed' : 'warning';
        }

        // Format package list for display
        $packageList = implode(', ', array_map(
            fn(string $p): string => str_replace(['typo3/cms-', 'typo3/'], '', $p),
            array_slice($sourcePackages, 0, 3)
        ));
        if (count($sourcePackages) > 3) {
            $packageList .= ' +' . (count($sourcePackages) - 3) . ' more';
        }

        return [
            'title' => sprintf('PHP Extension: %s', $extension),
            'description' => sprintf(
                '%s by %s',
                $required ? 'Required' : 'Recommended',
                $packageList
            ),
            'status' => $status,
            'packages' => $sourcePackages,
        ];
    }

    /**
     * Check memory limit
     *
     * @return array{title: string, description: string, status: string}
     */
    private function checkMemoryLimit(): array
    {
        $memoryLimit = (string)(ini_get('memory_limit') ?: '128M');
        $bytes = ByteConverter::toBytes($memoryLimit);

        $status = 'passed';
        if ($bytes !== -1 && $bytes < self::MIN_MEMORY_BYTES) {
            $status = 'warning';
        }

        return [
            'title' => 'Memory Limit',
            'description' => sprintf(
                'Recommended: 256MB or higher (Current: %s)',
                $memoryLimit
            ),
            'status' => $status,
        ];
    }

    /**
     * @return array{title: string, description: string, status: string}
     */
    public function checkFilePermissions(): array
    {
        $directory = $this->infoService->getInstallDirectory();

        return [
            'title' => 'File Permissions',
            'description' => sprintf('Installation directory must be writable (%s)', $directory),
            'status' => is_writable(file_exists($directory) ? $directory : dirname($directory)) ? 'passed' : 'failed',
        ];
    }

    /**
     * Fetch platform requirements for a package compatible with given TYPO3 version
     *
     * @return array{php: string|null, required: array<string>, suggested: array<string>}
     */
    private function fetchPackageRequirements(string $packageName, string $typo3Version): array
    {
        $emptyResult = ['php' => null, 'required' => [], 'suggested' => []];

        try {
            // Find version compatible with TYPO3 version
            foreach ($this->packagist->getVersions($packageName) as $versionString => $versionData) {
                $versionStr = (string)$versionString;

                // Skip dev versions
                if (str_contains($versionStr, 'dev')) {
                    continue;
                }

                $require = isset($versionData['require']) && is_array($versionData['require'])
                    ? $versionData['require']
                    : [];

                $coreConstraint = isset($require['typo3/cms-core']) && is_string($require['typo3/cms-core'])
                    ? $require['typo3/cms-core']
                    // The core has no constraint for itself
                    : ($packageName === 'typo3/cms-core' ? $versionStr : null);

                // For TYPO3 packages, check core compatibility
                if ($coreConstraint !== null) {
                    $testVersion = $typo3Version . '.0';
                    if (!Semver::satisfies($testVersion, $coreConstraint)) {
                        continue;
                    }
                }

                // Extract requirements
                $phpConstraint = isset($require['php']) && is_string($require['php'])
                    ? $require['php']
                    : null;
                $requiredExt = [];
                $suggestedExt = [];

                foreach ($require as $key => $constraint) {
                    $keyStr = (string)$key;
                    if (str_starts_with($keyStr, 'ext-')) {
                        $requiredExt[] = substr($keyStr, 4); // Remove 'ext-' prefix
                    }
                }

                $suggest = isset($versionData['suggest']) && is_array($versionData['suggest'])
                    ? $versionData['suggest']
                    : [];
                foreach ($suggest as $key => $description) {
                    $keyStr = (string)$key;
                    if (str_starts_with($keyStr, 'ext-')) {
                        $suggestedExt[] = substr($keyStr, 4);
                    }
                }

                return [
                    'php' => $phpConstraint,
                    'required' => $requiredExt,
                    'suggested' => $suggestedExt,
                ];
            }

            return $emptyResult;
        } catch (\Throwable $e) {
            return $emptyResult;
        }
    }

    /**
     * Aggregate platform requirements from all selected packages
     *
     * @param array<string> $packages
     * @return array{php: string, required: array<string, array<string>>, suggested: array<string, array<string>>}
     */
    private function aggregatePackageRequirements(array $packages, string $typo3Version): array
    {
        // Pre-warm cache for all packages at once
        $this->packagist->preload($packages);

        $phpConstraints = [];
        /** @var array<string, array<string>> $requiredExtensions */
        $requiredExtensions = [];  // ext => [packages that need it]
        /** @var array<string, array<string>> $suggestedExtensions */
        $suggestedExtensions = []; // ext => [packages that suggest it]

        foreach ($packages as $packageName) {
            $requirements = $this->fetchPackageRequirements($packageName, $typo3Version);

            if ($requirements['php'] !== null) {
                $phpConstraints[] = $requirements['php'];
            }

            foreach ($requirements['required'] as $ext) {
                if (!isset($requiredExtensions[$ext])) {
                    $requiredExtensions[$ext] = [];
                }
                $requiredExtensions[$ext][] = $packageName;
            }

            foreach ($requirements['suggested'] as $ext) {
                // Only suggest if not already required
                if (!isset($requiredExtensions[$ext])) {
                    if (!isset($suggestedExtensions[$ext])) {
                        $suggestedExtensions[$ext] = [];
                    }
                    $suggestedExtensions[$ext][] = $packageName;
                }
            }
        }

        // All packages of a TYPO3 version have the same PHP constraint, some have none
        $mergedPhp = '^8.2';
        if (!empty($phpConstraints)) {
            $mergedPhp = $phpConstraints[0];
        }

        return [
            'php' => $mergedPhp,
            'required' => $requiredExtensions,
            'suggested' => $suggestedExtensions,
        ];
    }
}

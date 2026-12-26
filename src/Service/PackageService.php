<?php

declare(strict_types=1);

namespace TYPO3\Installer\Service;

use Composer\Semver\Semver;

/**
 * Provides the TYPO3 versions and packages that can be installed
 */
class PackageService
{
    /**
     * Required core packages that must always be installed
     */
    private const REQUIRED_PACKAGES = [
        'typo3/cms-core',
        'typo3/cms-backend',
        'typo3/cms-frontend',
        'typo3/cms-filelist',
        'typo3/cms-fluid',
        'typo3/cms-install',
        'typo3/cms-setup',
        'typo3/cms-recycler',
        'typo3/cms-impexp',
        // @todo: Dunno yet, if this is a good idea. Time will tell.
        'typo3/theme-camino',
    ];

    /**
     * Packages to exclude from the list (not actual system extensions)
     */
    private const EXCLUDED_PACKAGES = [
        'typo3/cms-composer-installers',
        'typo3/cms-styleguide',
        'typo3/cms-cli',
        // Replaced by the Package Manager
        'typo3/cms-extensionmanager',
        // No v14.1 version as of today, leads to stability issues with composer
        'typo3/cms-base-distribution',
        // Not working in v13.4/v14.1
        'typo3/cms-introduction',
    ];

    /**
     * Additional packages to include (searched separately)
     */
    private const ADDITIONAL_PACKAGE_PREFIXES = [
        'typo3/theme-',
    ];

    /**
     * Recommended packages that should be pre-selected
     */
    private const RECOMMENDED_PACKAGES = [
        'typo3/cms-rte-ckeditor',
        'typo3/cms-beuser',
        'typo3/cms-setup',
        'typo3/cms-viewpage',
        'typo3/cms-seo',
        'typo3/cms-scheduler',
        'typo3/cms-form',
        'typo3/cms-redirects',
        'typo3/cms-linkvalidator',
    ];

    /**
     * Minimum supported TYPO3 version
     */
    public const MIN_TYPO3_VERSION = '14.2';

    /**
     * Cached packages list (keyed by version)
     *
     * @var array<string, array<string, array{name: string, description: string, required: bool}>>
     */
    private array $cachedPackages = [];

    /**
     * Cached TYPO3 versions
     *
     * @var array<array{version: string, latest: string}>|null
     */
    private ?array $cachedVersions = null;

    public function __construct(private readonly PackagistClient $packagist = new PackagistClient()) {}

    /**
     * Get available TYPO3 versions, starting with MIN_TYPO3_VERSION
     *
     * @return array<array{version: string, latest: string}>
     */
    public function getAvailableTypo3Versions(): array
    {
        if ($this->cachedVersions !== null) {
            return $this->cachedVersions;
        }

        $versions = [];

        try {
            $packageVersions = $this->packagist->getVersions('typo3/cms-core');
            if ($packageVersions === []) {
                throw new \RuntimeException('Failed to fetch TYPO3 versions');
            }

            // Group versions by major and find latest minor.patch for each
            /** @var array<string, array{minor: int, patch: int, full: string, majorMinor: string}> $versionGroups */
            $versionGroups = [];
            foreach (array_keys($packageVersions) as $versionStr) {
                $versionStr = (string)$versionStr;
                // Skip dev versions
                if (str_contains($versionStr, 'dev')) {
                    continue;
                }

                // Parse version (e.g., "v14.2.0" or "14.2.0")
                if (!preg_match('/^v?(\d+)\.(\d+)\.(\d+)$/', $versionStr, $matches)) {
                    continue;
                }

                $major = (int)$matches[1];
                $minor = (int)$matches[2];
                $patch = (int)$matches[3];

                // Only include versions >= MIN_TYPO3_VERSION
                $majorMinor = sprintf('%d.%d', $major, $minor);
                if (version_compare($majorMinor, self::MIN_TYPO3_VERSION, '<')) {
                    continue;
                }

                $majorKey = (string)$major;

                // Track the latest minor.patch version for each major
                if (!isset($versionGroups[$majorKey])) {
                    $versionGroups[$majorKey] = [
                        'minor' => $minor,
                        'patch' => $patch,
                        'full' => $versionStr,
                        'majorMinor' => $majorMinor,
                    ];
                } elseif ($minor > $versionGroups[$majorKey]['minor']
                    || ($minor === $versionGroups[$majorKey]['minor'] && $patch > $versionGroups[$majorKey]['patch'])
                ) {
                    $versionGroups[$majorKey] = [
                        'minor' => $minor,
                        'patch' => $patch,
                        'full' => $versionStr,
                        'majorMinor' => $majorMinor,
                    ];
                }
            }

            // Convert to output format and sort
            foreach ($versionGroups as $majorKey => $info) {
                $versions[] = [
                    'version' => $info['majorMinor'],  // e.g., "14.1" (not just "14")
                    'latest' => $info['full'],
                ];
            }

            // Sort by version descending (newest first)
            usort($versions, fn(array $a, array $b): int => version_compare($b['version'], $a['version']));
        } catch (\Throwable $e) {
            // Fallback to known versions
            $versions = [
                ['version' => self::MIN_TYPO3_VERSION, 'latest' => self::MIN_TYPO3_VERSION . '.0'],
            ];
        }

        $this->cachedVersions = $versions;

        return $versions;
    }

    /**
     * Get all available TYPO3 packages for a specific version
     *
     * Fetches packages dynamically from Packagist and filters by compatibility.
     *
     * @return array<string, array{name: string, description: string, required: bool}>
     */
    public function getAvailablePackages(string $typo3Version = self::MIN_TYPO3_VERSION): array
    {
        if (isset($this->cachedPackages[$typo3Version])) {
            return $this->cachedPackages[$typo3Version];
        }

        $packages = $this->fetchPackagesForVersion($typo3Version);
        $this->cachedPackages[$typo3Version] = $packages;

        return $packages;
    }

    /**
     * Fetch TYPO3 CMS packages from Packagist API filtered by version
     *
     * @return array<string, array{name: string, description: string, required: bool}>
     */
    private function fetchPackagesForVersion(string $typo3Version): array
    {
        $packages = [];

        try {
            // Search for typo3/cms-* packages
            $allResults = $this->packagist->search('typo3/cms-');

            // Also search for additional package prefixes (e.g., typo3/theme-*)
            foreach (self::ADDITIONAL_PACKAGE_PREFIXES as $prefix) {
                $additionalResults = $this->packagist->search($prefix);
                $allResults = array_merge($allResults, $additionalResults);
            }

            // Filter and collect package names for batch metadata fetching
            $packageNames = [];
            foreach ($allResults as $package) {
                if (!isset($package['name'], $package['description'])) {
                    continue;
                }

                $packageName = $package['name'];

                // Only include typo3/cms-* or typo3/theme-* packages
                if (!$this->isAllowedPackage($packageName)) {
                    continue;
                }

                // Exclude non-system extension packages
                if (in_array($packageName, self::EXCLUDED_PACKAGES, true)) {
                    continue;
                }

                $packageNames[$packageName] = $package['description'];
            }

            // Pre-warm cache with all package metadata URLs to minimize API calls
            $this->packagist->preload(array_keys($packageNames));

            // Now check compatibility using cached metadata
            foreach ($packageNames as $packageName => $description) {
                // Check if package is compatible with selected TYPO3 version
                if (!$this->isPackageCompatibleWithVersion($packageName, $typo3Version)) {
                    continue;
                }

                $isRequired = in_array($packageName, self::REQUIRED_PACKAGES, true);

                $packages[$packageName] = [
                    'name' => $this->formatPackageName($packageName),
                    'description' => $description,
                    'required' => $isRequired,
                ];
            }

            // Ensure all required packages are present (they might not appear in search)
            foreach (self::REQUIRED_PACKAGES as $requiredPackage) {
                if (!isset($packages[$requiredPackage])) {
                    $packages[$requiredPackage] = [
                        'name' => $this->formatPackageName($requiredPackage),
                        'description' => 'TYPO3 Core package (required)',
                        'required' => true,
                    ];
                }
            }

            // Sort packages: required first, then alphabetically
            uasort($packages, function (array $a, array $b): int {
                if ($a['required'] !== $b['required']) {
                    return $b['required'] <=> $a['required'];
                }
                return $a['name'] <=> $b['name'];
            });
        } catch (\Throwable $e) {
            // Fallback: return only required packages if search fails
            foreach (self::REQUIRED_PACKAGES as $packageName) {
                $packages[$packageName] = [
                    'name' => $this->formatPackageName($packageName),
                    'description' => 'Core TYPO3 package',
                    'required' => true,
                ];
            }
        }

        return $packages;
    }

    /**
     * Check if a package name is allowed (matches allowed prefixes)
     */
    private function isAllowedPackage(string $packageName): bool
    {
        if (str_starts_with($packageName, 'typo3/cms-')) {
            return true;
        }

        foreach (self::ADDITIONAL_PACKAGE_PREFIXES as $prefix) {
            if (str_starts_with($packageName, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check if a package has a version compatible with the specified TYPO3 version
     */
    private function isPackageCompatibleWithVersion(string $packageName, string $typo3Version): bool
    {
        try {
            // Check each version of the package
            foreach ($this->packagist->getVersions($packageName) as $versionString => $versionData) {
                $versionStr = (string)$versionString;
                // Skip dev versions
                if (str_contains($versionStr, 'dev')) {
                    continue;
                }

                // Check if this package version requires a compatible typo3/cms-core
                $require = isset($versionData['require']) && is_array($versionData['require'])
                    ? $versionData['require']
                    : [];
                $coreConstraint = isset($require['typo3/cms-core']) && is_string($require['typo3/cms-core'])
                    ? $require['typo3/cms-core']
                    : null;

                if ($coreConstraint === null) {
                    continue;
                }

                // Check if the constraint matches our target version
                // We need to check if any version in the typo3Version range satisfies the constraint
                $testVersion = $typo3Version . '.0';
                if (Semver::satisfies($testVersion, $coreConstraint)) {
                    return true;
                }
            }

            return false;
        } catch (\Throwable $e) {
            // If we can't check, assume compatible to be safe
            return true;
        }
    }

    /**
     * Format package name from typo3/cms-xyz to a human-readable name
     */
    private function formatPackageName(string $packageName): string
    {
        // Remove vendor prefix
        $name = str_replace('typo3/cms-', '', $packageName);

        // Convert hyphens to spaces and capitalize
        $name = str_replace('-', ' ', $name);

        return ucwords($name);
    }

    /**
     * Get the list of required (core) packages
     *
     * @return array<string>
     */
    public function getRequiredPackages(): array
    {
        return self::REQUIRED_PACKAGES;
    }

    /**
     * Get the list of recommended packages for pre-selection
     *
     * @return array<string>
     */
    public function getRecommendedPackages(): array
    {
        return self::RECOMMENDED_PACKAGES;
    }

    /**
     * Validate that a list of packages is valid
     *
     * @param array<string> $packages
     * @return array{valid: bool, errors: array<string>}
     */
    public function validatePackageSelection(array $packages, string $typo3Version = self::MIN_TYPO3_VERSION): array
    {
        $errors = [];
        $allPackages = $this->getAllPackageNames($typo3Version);
        $requiredPackages = $this->getRequiredPackages();

        // Check all required packages are included
        foreach ($requiredPackages as $required) {
            if (!in_array($required, $packages, true)) {
                $errors[] = sprintf('Required package "%s" must be selected', $required);
            }
        }

        // Check all selected packages are valid
        foreach ($packages as $package) {
            if (!in_array($package, $allPackages, true)) {
                $errors[] = sprintf('Unknown package "%s"', $package);
            }
        }

        return [
            'valid' => empty($errors),
            'errors' => $errors,
        ];
    }

    /**
     * Get all package names as a flat list
     *
     * @return array<string>
     */
    private function getAllPackageNames(string $typo3Version = self::MIN_TYPO3_VERSION): array
    {
        return array_keys($this->getAvailablePackages($typo3Version));
    }
}

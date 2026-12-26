<?php

declare(strict_types=1);

namespace TYPO3\Installer\Service;

/**
 * Reads package data from packagist.org
 */
class PackagistClient
{
    private const SEARCH_URL = 'https://packagist.org/search.json?q=%s&per_page=100';
    private const PACKAGE_URL = 'https://repo.packagist.org/p2/%s.json';

    /**
     * @var array<string, array<string, array<mixed>>>
     */
    private array $versions = [];

    public function __construct(private readonly HttpClient $httpClient = new HttpClient()) {}

    /**
     * @return array<int, array{name?: string, description?: string}>
     */
    public function search(string $query): array
    {
        $data = $this->httpClient->getJson(sprintf(self::SEARCH_URL, urlencode($query)));
        if (!is_array($data['results'] ?? null)) {
            return [];
        }

        /** @var array<int, array{name?: string, description?: string}> $results */
        $results = $data['results'];

        return $results;
    }

    /**
     * Fetch several packages with concurrent requests
     *
     * @param array<string> $packageNames
     */
    public function preload(array $packageNames): void
    {
        $missing = array_filter($packageNames, fn(string $name): bool => !isset($this->versions[$name]));
        if ($missing !== []) {
            $this->httpClient->preWarmCache(array_values(array_map(
                static fn(string $name): string => sprintf(self::PACKAGE_URL, $name),
                $missing
            )));
        }
    }

    /**
     * @return array<string, array<mixed>> composer.json data by version, newest first. Empty if the package can't be loaded
     */
    public function getVersions(string $packageName): array
    {
        if (isset($this->versions[$packageName])) {
            return $this->versions[$packageName];
        }

        $packages = $this->httpClient->getJson(sprintf(self::PACKAGE_URL, $packageName))['packages'] ?? null;
        $entries = is_array($packages) ? $packages[$packageName] ?? null : null;
        if (!is_array($entries)) {
            return [];
        }

        // Packagist only sends what differs from the previous version, see composer/metadata-minifier
        $versions = [];
        $current = [];
        foreach ($entries as $entry) {
            if (is_array($entry) && is_string($entry['version'] ?? null)) {
                $current = array_filter([...$current, ...$entry], static fn(mixed $value): bool => $value !== '__unset');
                $versions[$entry['version']] = $current;
            }
        }

        return $this->versions[$packageName] = $versions;
    }
}

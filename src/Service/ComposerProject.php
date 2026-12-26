<?php

declare(strict_types=1);

namespace TYPO3\Installer\Service;

use Symfony\Component\Filesystem\Filesystem;

/**
 * Creates the Composer project of the site with the shipped Composer
 */
class ComposerProject
{
    /**
     * Replaces typo3/cms-extensionmanager. Without it, users of the installer
     * have no way to manage extensions. It has its own versions.
     */
    private const PACKAGE_MANAGER = 'ochorocho/package-manager';

    private ?string $composerPath = null;

    public function __construct(
        private readonly PhpScriptRunner $runner,
        private readonly InstallationInfoService $infoService,
        private readonly string $directory,
        private readonly Filesystem $filesystem = new Filesystem()
    ) {}

    public function create(string $authorName, string $authorEmail): void
    {
        $arguments = ['init', '--name=typo3/site', '--description=TYPO3 CMS Site', '--type=project', '--no-interaction'];
        if ($authorName !== '' && $authorEmail !== '') {
            $arguments[] = '--author=' . $authorName . ' <' . $authorEmail . '>';
        }
        $this->runComposer($arguments);

        $this->addTypo3Configuration();
    }

    /**
     * @param array<string> $packages
     */
    public function requirePackages(array $packages, string $typo3Version): void
    {
        if ($packages === []) {
            throw new \RuntimeException('No packages selected for installation');
        }

        $arguments = ['require', '--no-interaction', '--prefer-dist'];
        foreach ($packages as $package) {
            $arguments[] = $package . ':^' . $typo3Version;
        }
        $arguments[] = self::PACKAGE_MANAGER;

        $this->runComposer($arguments);
    }

    public function dumpAutoload(): void
    {
        $this->runComposer(['dump-autoload']);
    }

    /**
     * Remove the extracted Composer and its cache
     */
    public function removeComposer(): void
    {
        $stateDirectory = $this->infoService->getStateDirectory();
        try {
            $this->filesystem->remove([$stateDirectory . '/composer.phar', $stateDirectory . '/composer-home']);
        } catch (\Exception) {
            // Leftover files don't affect the installed site
        }
    }

    private function addTypo3Configuration(): void
    {
        $file = $this->directory . '/composer.json';
        $configuration = json_decode((string)@file_get_contents($file), true);
        if (!is_array($configuration)) {
            throw new \RuntimeException('Could not read composer.json');
        }

        // Has to be an object, but "composer init" may create an empty array
        if (($configuration['require'] ?? []) === []) {
            $configuration['require'] = new \stdClass();
        }
        $configuration['config'] = [
            'allow-plugins' => [
                'typo3/class-alias-loader' => true,
                'typo3/cms-composer-installers' => true,
            ],
            'sort-packages' => true,
        ];
        $configuration['extra'] = ['typo3/cms' => ['web-dir' => $this->infoService->getWebDir()]];

        file_put_contents($file, json_encode($configuration, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
    }

    /**
     * @param list<string> $arguments
     */
    private function runComposer(array $arguments): void
    {
        $this->runner->run($this->getComposerPath(), $arguments, [
            'COMPOSER_HOME' => $this->infoService->getStateDirectory() . '/composer-home',
            'COMPOSER' => $this->directory . '/composer.json',
            // Composer would run the TYPO3 CLI with the PHP binary it finds, which may be the wrong one
            'TYPO3_SKIP_ASSET_PUBLISH' => '1',
        ], 'Composer command');
    }

    /**
     * PHP can't execute a PHAR inside another PHAR, so it is extracted first
     */
    private function getComposerPath(): string
    {
        if ($this->composerPath !== null) {
            return $this->composerPath;
        }

        $source = dirname(__DIR__, 2) . '/resources/composer.phar';
        if (!$this->infoService->isRunningFromPhar()) {
            return $this->composerPath = $source;
        }

        $target = $this->infoService->getStateDirectory() . '/composer.phar';
        if (!copy($source, $target)) {
            throw new \RuntimeException(sprintf('Failed to extract composer.phar to: %s', $target));
        }

        return $this->composerPath = $target;
    }
}

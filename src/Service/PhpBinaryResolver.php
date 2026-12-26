<?php

declare(strict_types=1);

namespace TYPO3\Installer\Service;

use Ochorocho\PhpCliDetector\DetectionResult;
use Ochorocho\PhpCliDetector\PhpCliDetector;

/**
 * Selects the PHP binary for the installation
 *
 * Falls back to a matching CGI binary on hosts without a CLI binary, because
 * Typo3Installer can run commands with both.
 */
class PhpBinaryResolver
{
    public function __construct(
        private readonly PhpCliDetector $detector = new PhpCliDetector()
    ) {}

    public function resolve(?string $composerPath = null): DetectionResult
    {
        $result = $this->detector->detect($composerPath);

        if (!$result->mismatch || $result->cgiBinary === null) {
            return $result;
        }

        return new DetectionResult(
            fpmVersion: $result->fpmVersion,
            cliBinary: $result->cgiBinary,
            cliVersion: $this->detector->validateBinaryWithDetails($result->cgiBinary)->version,
            mismatch: false,
            detectionMethod: 'cgi',
            cgiBinary: $result->cgiBinary
        );
    }
}

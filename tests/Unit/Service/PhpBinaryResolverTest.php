<?php

declare(strict_types=1);

namespace TYPO3\Installer\Tests\Unit\Service;

use Ochorocho\PhpCliDetector\BinaryValidationResult;
use Ochorocho\PhpCliDetector\DetectionResult;
use Ochorocho\PhpCliDetector\PhpCliDetector;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TYPO3\Installer\Service\PhpBinaryResolver;

class PhpBinaryResolverTest extends TestCase
{
    #[Test]
    public function matchingCliBinaryIsUsed(): void
    {
        $detected = new DetectionResult('8.3.0', '/usr/bin/php', '8.3.0', false, [], 'candidates');

        self::assertSame($detected, $this->createResolver($detected)->resolve());
    }

    #[Test]
    public function mismatchWithoutCgiBinaryIsKept(): void
    {
        $detected = new DetectionResult('8.3.0', '/usr/bin/php', '8.2.0', true);

        self::assertSame($detected, $this->createResolver($detected)->resolve());
    }

    #[Test]
    public function matchingCgiBinaryIsPreferredOverCliBinaryWithOtherVersion(): void
    {
        $detected = new DetectionResult('8.3.0', '/usr/bin/php', '8.2.0', true, [], null, '/usr/bin/php-cgi');

        $result = $this->createResolver($detected)->resolve();

        self::assertFalse($result->mismatch);
        self::assertSame('/usr/bin/php-cgi', $result->cliBinary);
        self::assertSame('8.3.1', $result->cliVersion);
        self::assertSame('cgi', $result->detectionMethod);
    }

    private function createResolver(DetectionResult $detected): PhpBinaryResolver
    {
        $detector = $this->createStub(PhpCliDetector::class);
        $detector->method('detect')->willReturn($detected);
        $detector->method('validateBinaryWithDetails')
            ->willReturn(BinaryValidationResult::wrapperScript('/usr/bin/php-cgi', '8.3.1', 'cgi-fcgi'));

        return new PhpBinaryResolver($detector);
    }
}

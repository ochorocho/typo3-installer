<?php

declare(strict_types=1);

namespace TYPO3\Installer\Tests\Unit\Service;

use PHPUnit\Framework\TestCase;
use TYPO3\Installer\Service\RequirementsChecker;

/**
 * Test case for RequirementsChecker
 */
class RequirementsCheckerTest extends TestCase
{
    private RequirementsChecker $checker;

    protected function setUp(): void
    {
        $this->checker = new RequirementsChecker();
    }

    public function testCheckReturnsArray(): void
    {
        $result = $this->checker->check();

        $this->assertIsArray($result);
        $this->assertNotEmpty($result);
    }

    public function testCheckIncludesPhpVersionRequirement(): void
    {
        $result = $this->checker->check();

        $phpVersionCheck = array_filter($result, static function (array $requirement): bool {
            return str_contains($requirement['title'], 'PHP Version');
        });

        $this->assertNotEmpty($phpVersionCheck, 'PHP Version check should be included in requirements');
    }

    public function testEachRequirementHasRequiredFields(): void
    {
        $result = $this->checker->check();

        foreach ($result as $requirement) {
            $this->assertArrayHasKey('title', $requirement);
            $this->assertArrayHasKey('description', $requirement);
            $this->assertArrayHasKey('status', $requirement);

            $this->assertContains(
                $requirement['status'],
                ['passed', 'failed', 'warning'],
                'Status must be one of: passed, failed, warning'
            );
        }
    }

    public function testPhpVersionRequirementPasses(): void
    {
        $result = $this->checker->check();

        $phpVersionCheck = array_filter($result, static function (array $requirement): bool {
            return str_contains($requirement['title'], 'PHP Version');
        });

        $phpVersionCheck = array_values($phpVersionCheck)[0];

        // Since we're running PHP 8.2+, this should pass
        $this->assertEquals('passed', $phpVersionCheck['status']);
    }
}

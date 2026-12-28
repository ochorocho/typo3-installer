<?php

declare(strict_types=1);

namespace TYPO3\Installer\Tests\Unit\Utility;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TYPO3\Installer\Utility\PhpInfo;

class PhpInfoTest extends TestCase
{
    /** Shortened output of PHP 8.4 with Apache mod_php */
    private const HTML = <<<'HTML'
        <html><body><div class="center">
        <h1 class="p">PHP Version 8.4.29</h1>
        <h1>Configuration</h1>
        <h2><a name="module_apache2handler" href="#module_apache2handler">apache2handler</a></h2>
        <table><tr><td class="e">Apache Version </td><td class="v">Apache/2.4 </td></tr></table>
        <h2>Apache Environment</h2>
        <table><tr><td class="e">DB_SECRET </td><td class="v">secret-environment </td></tr></table>
        <h2>HTTP Headers Information</h2>
        <table><tr><td class="e">Cookie </td><td class="v">secret-cookie </td></tr></table>
        <h2><a name="module_core" href="#module_core">Core</a></h2>
        <table><tr><td class="e">memory_limit</td><td class="v">256M</td></tr></table>
        <h2>PHP License</h2>
        <table><tr><td>License text</td></tr></table>
        </div></body></html>
        HTML;

    #[Test]
    public function dataOfTheRequestAndTheServerIsRemoved(): void
    {
        $html = PhpInfo::removeSensitiveSections(self::HTML);

        self::assertStringNotContainsString('secret-', $html);
        self::assertStringNotContainsString('HTTP Headers', $html);
    }

    #[Test]
    public function remainingSectionsAreComplete(): void
    {
        $html = PhpInfo::removeSensitiveSections(self::HTML);

        foreach (['PHP Version 8.4.29', 'Apache/2.4', 'memory_limit', 'License text', '</div></body></html>'] as $expected) {
            self::assertStringContainsString($expected, $html);
        }
    }

    #[Test]
    public function sensitiveSectionAtTheEndIsRemoved(): void
    {
        $html = PhpInfo::removeSensitiveSections('<h2>Environment</h2><table>secret</table></div></body></html>');

        self::assertSame('</div></body></html>', $html);
    }
}

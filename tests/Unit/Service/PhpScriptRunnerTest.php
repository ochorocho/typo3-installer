<?php

declare(strict_types=1);

namespace TYPO3\Installer\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TYPO3\Installer\Service\PhpScriptRunner;

class PhpScriptRunnerTest extends TestCase
{
    private string $script;

    /** @var list<string> */
    private array $lines = [];

    protected function setUp(): void
    {
        $this->script = (string)tempnam(sys_get_temp_dir(), 'runner-test-');
    }

    protected function tearDown(): void
    {
        unlink($this->script);
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function modeProvider(): array
    {
        return ['CLI' => [false], 'CGI wrapper' => [true]];
    }

    #[Test]
    #[DataProvider('modeProvider')]
    public function scriptGetsArgumentsAndEnvironment(bool $isCgi): void
    {
        $this->runScript('echo implode("|", array_slice($argv, 1)), "\n", getenv("SECRET"), "\n"; fwrite(fopen("php://stderr", "w"), "warning");', $isCgi);

        self::assertContains('--name=My "site"|$x', $this->lines);
        self::assertContains('p@ss', $this->lines);
        self::assertContains('warning', $this->lines);
    }

    #[Test]
    #[DataProvider('modeProvider')]
    public function failureContainsLabelAndOutput(bool $isCgi): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/^Test command failed: .*Something is wrong/s');

        $this->runScript('echo "Something is wrong"; exit(3);', $isCgi);
    }

    #[Test]
    public function rejectedCliBinaryIsRepeatedWithCgiWrapper(): void
    {
        $this->runScript('if (!str_contains($_SERVER["SCRIPT_FILENAME"], "php-cgi-wrapper-")) { echo "does not support non-CLI SAPIs"; exit(1); } echo "Works";', false);

        self::assertContains('[INFO] Composer rejected non-CLI SAPI — retrying via CGI wrapper', $this->lines);
        self::assertContains('Works', $this->lines);
    }

    #[Test]
    public function wrapperBehavesLikeCli(): void
    {
        $this->runScript('namespace TYPO3\CMS\Core\Console; echo PHP_SAPI, " ", ini_get("max_execution_time"), "\n", getcwd(), "\n";', true);

        self::assertContains('cli 0', $this->lines);
        self::assertContains(realpath(sys_get_temp_dir()), $this->lines);
    }

    #[Test]
    public function refusalOfTypo3CliIsAnErrorDespiteItsExitCode(): void
    {
        $this->expectExceptionMessage('Test command failed: Not called from a command line interface');

        $this->runScript('echo "Not called from a command line interface (e.g. a shell or scheduler).";', false);
    }

    #[Test]
    public function wrapperWithSecretsIsRemoved(): void
    {
        $this->runScript('echo $_SERVER["SCRIPT_FILENAME"], "\n";', true);

        $wrapper = $this->lines[1];
        self::assertStringContainsString('php-cgi-wrapper-', $wrapper);
        self::assertFileDoesNotExist($wrapper);
    }

    private function runScript(string $code, bool $isCgi): void
    {
        file_put_contents($this->script, '<?php ' . $code);
        $runner = new PhpScriptRunner(
            PHP_BINARY,
            sys_get_temp_dir(),
            function (string $line): void {
                $this->lines[] = $line;
            },
            $isCgi
        );
        $runner->run($this->script, ['--name=My "site"', '$x'], ['SECRET' => 'p@ss'], 'Test command');
    }
}

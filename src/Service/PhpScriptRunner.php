<?php

declare(strict_types=1);

namespace TYPO3\Installer\Service;

use Ochorocho\PhpCliDetector\CgiRuntime;
use Ochorocho\PhpCliDetector\SapiDetector;
use Symfony\Component\Process\Process;

/**
 * Runs PHP scripts like Composer and the TYPO3 CLI, also if the host only has a CGI binary
 */
class PhpScriptRunner
{
    /**
     * Slow shared hosts need several minutes
     */
    private const TIMEOUT_SECONDS = 900;

    private const POLL_INTERVAL_US = 200_000;

    /**
     * Part of the error if Composer doesn't accept the PHP binary
     */
    private const COMPOSER_SAPI_ERROR = 'non-CLI SAPIs';

    private const COMPOSER_SAPI_WARNING = 'Composer should be invoked via the CLI';

    private bool $isCgi;

    /** @var \Closure(string): void */
    private \Closure $output;

    /**
     * @param (callable(string): void)|null $outputCallback Called with each output line
     */
    public function __construct(
        private readonly string $phpBinary,
        private readonly string $workingDirectory,
        ?callable $outputCallback = null,
        ?bool $isCgi = null
    ) {
        $this->output = $outputCallback !== null ? $outputCallback(...) : static function (string $line): void {};
        $this->isCgi = $isCgi ?? (new SapiDetector())->isCgi($phpBinary);
        if ($this->isCgi) {
            $this->writeLine('[INFO] Detected CGI SAPI for PHP binary — using CGI wrapper mode');
        }
    }

    public function writeLine(string $line): void
    {
        ($this->output)($line);
    }

    /**
     * @param list<string> $arguments
     * @param array<string, string> $environment
     * @param string $label Name of the command in the error message
     */
    public function run(string $script, array $arguments, array $environment, string $label): void
    {
        $process = $this->isCgi
            ? $this->executeWithCgi($script, $arguments, $environment)
            : $this->execute([$this->phpBinary, $script, ...$arguments], $environment);

        if (!$this->isCgi && !$process->isSuccessful() && str_contains($this->getErrorMessage($process), self::COMPOSER_SAPI_ERROR)) {
            $this->isCgi = true;
            $this->writeLine('[INFO] Composer rejected non-CLI SAPI — retrying via CGI wrapper');
            $process = $this->executeWithCgi($script, $arguments, $environment);
        }

        if (!$process->isSuccessful()) {
            throw new \RuntimeException(sprintf('%s failed: %s', $label, $this->getErrorMessage($process) ?: 'Unknown error'));
        }
    }

    /**
     * @param list<string> $arguments
     * @param array<string, string> $environment
     */
    private function executeWithCgi(string $script, array $arguments, array $environment): Process
    {
        $wrapper = CgiRuntime::createWrapperScript($script, [$script, ...$arguments]);
        try {
            return $this->execute(CgiRuntime::buildCommand($this->phpBinary, $wrapper), $environment);
        } finally {
            @unlink($wrapper);
        }
    }

    /**
     * Pass the output on while the process is running
     *
     * @param list<string> $command
     * @param array<string, string> $environment
     */
    private function execute(array $command, array $environment): Process
    {
        // Don't pass the variables of the web request on, they make php-cgi run the installer again
        $environment += CgiRuntime::getCleanEnvironment();
        $process = new Process($command, $this->workingDirectory, $environment, null, self::TIMEOUT_SECONDS);
        $output = new LineBuffer($this->isCgi);
        $errorOutput = new LineBuffer();

        $process->start();
        do {
            $isRunning = $process->isRunning();
            if ($isRunning) {
                $process->checkTimeout();
            }
            $this->writeLines($output->add($process->getIncrementalOutput()));
            $this->writeLines($errorOutput->add($process->getIncrementalErrorOutput()));
            if ($isRunning) {
                usleep(self::POLL_INTERVAL_US);
            }
        } while ($isRunning);
        $this->writeLines([...$output->flush(), ...$errorOutput->flush()]);

        return $process;
    }

    /**
     * @param list<string> $lines
     */
    private function writeLines(array $lines): void
    {
        foreach ($lines as $line) {
            if (!str_contains($line, self::COMPOSER_SAPI_WARNING)) {
                $this->writeLine($line);
            }
        }
    }

    private function getErrorMessage(Process $process): string
    {
        $output = $process->getOutput();
        if ($this->isCgi) {
            $output = CgiRuntime::stripHeaders($output);
        }

        return trim($process->getErrorOutput() . "\n" . $output);
    }
}

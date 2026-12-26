<?php

declare(strict_types=1);

namespace TYPO3\Installer\Service;

/**
 * Splits process output into lines, regardless of where the chunks are cut
 */
final class LineBuffer
{
    private string $rest = '';

    /**
     * @param bool $skipHeaders Remove the HTTP headers that a CGI binary prints first
     */
    public function __construct(private bool $skipHeaders = false) {}

    /**
     * @return list<string> Complete lines, without empty ones
     */
    public function add(string $chunk): array
    {
        $lines = explode("\n", $this->rest . $chunk);
        $this->rest = array_pop($lines);

        return $this->filter($lines);
    }

    /**
     * @return list<string> The last line, if it has no line break
     */
    public function flush(): array
    {
        $lines = [$this->rest];
        $this->rest = '';

        return $this->filter($lines);
    }

    /**
     * @param list<string> $lines
     * @return list<string>
     */
    private function filter(array $lines): array
    {
        $result = [];
        foreach ($lines as $line) {
            $line = trim($line);
            if ($this->skipHeaders) {
                $isHeader = preg_match('/^[A-Za-z][A-Za-z0-9-]*:\s/', $line) === 1;
                // The headers end with an empty line
                $this->skipHeaders = $isHeader;
                if ($isHeader) {
                    continue;
                }
            }
            if ($line !== '') {
                $result[] = $line;
            }
        }

        return $result;
    }
}

<?php

declare(strict_types=1);

namespace TYPO3\Installer\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TYPO3\Installer\Service\LineBuffer;

class LineBufferTest extends TestCase
{
    #[Test]
    public function linesAreCompleteEvenIfTheyArriveInParts(): void
    {
        $buffer = new LineBuffer();

        self::assertSame([], $buffer->add('Installing typo3/cms'));
        self::assertSame(['Installing typo3/cms-core'], $buffer->add("-core\n\nDone"));
        self::assertSame(['Done'], $buffer->flush());
        self::assertSame([], $buffer->flush());
    }

    #[Test]
    public function onlyHeadersAtTheStartAreRemoved(): void
    {
        $buffer = new LineBuffer(skipHeaders: true);

        self::assertSame([], $buffer->add("X-Powered-By: PHP/8.4\r\nContent-ty"));
        self::assertSame(['First line'], $buffer->add("pe: text/html\r\n\r\nFirst line\n"));
        self::assertSame(['Note: this is no header', 'Last line'], $buffer->add("Note: this is no header\n\nLast line\n"));
    }

    #[Test]
    public function outputWithoutHeadersIsKept(): void
    {
        self::assertSame(['First line', 'Note: text'], (new LineBuffer(skipHeaders: true))->add("First line\nNote: text\n"));
    }
}

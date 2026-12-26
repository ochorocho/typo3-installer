<?php

declare(strict_types=1);

namespace TYPO3\Installer\Tests\Unit\Utility;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TYPO3\Installer\Utility\ByteConverter;

/**
 * Test case for ByteConverter
 */
class ByteConverterTest extends TestCase
{
    #[DataProvider('bytesConversionDataProvider')]
    public function testToBytes(string $input, int $expected): void
    {
        $result = ByteConverter::toBytes($input);

        $this->assertSame($expected, $result);
    }

    /**
     * @return array<string, array{string, int}>
     */
    public static function bytesConversionDataProvider(): array
    {
        return [
            'kilobytes lowercase' => ['512k', 512 * 1024],
            'kilobytes uppercase' => ['512K', 512 * 1024],
            'megabytes lowercase' => ['128m', 128 * 1024 * 1024],
            'megabytes uppercase' => ['128M', 128 * 1024 * 1024],
            'megabytes with 256' => ['256M', 256 * 1024 * 1024],
            'gigabytes lowercase' => ['1g', 1024 * 1024 * 1024],
            'gigabytes uppercase' => ['1G', 1024 * 1024 * 1024],
            'gigabytes with 2' => ['2G', 2 * 1024 * 1024 * 1024],
            'unlimited' => ['-1', -1],
            'bytes only' => ['1024', 1024],
            'bytes with spaces' => ['  512m  ', 512 * 1024 * 1024],
            'zero' => ['0', 0],
        ];
    }
}

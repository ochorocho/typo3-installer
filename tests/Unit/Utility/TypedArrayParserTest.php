<?php

declare(strict_types=1);

namespace TYPO3\Installer\Tests\Unit\Utility;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TYPO3\Installer\Utility\TypedArrayParser;

/**
 * Test case for TypedArrayParser
 */
class TypedArrayParserTest extends TestCase
{
    #[Test]
    #[DataProvider('getStringDataProvider')]
    public function getStringReturnsCorrectValue(array $data, string $key, string $default, string $expected): void
    {
        $result = TypedArrayParser::getString($data, $key, $default);
        $this->assertSame($expected, $result);
    }

    /**
     * @return array<string, array{array<string, mixed>, string, string, string}>
     */
    public static function getStringDataProvider(): array
    {
        return [
            'existing string' => [['key' => 'value'], 'key', '', 'value'],
            'missing key uses default' => [[], 'key', 'default', 'default'],
            'null value uses default' => [['key' => null], 'key', 'default', 'default'],
            'integer returns default' => [['key' => 123], 'key', 'default', 'default'],
            'array returns default' => [['key' => ['nested']], 'key', 'default', 'default'],
            'empty string is valid' => [['key' => ''], 'key', 'default', ''],
        ];
    }

    #[Test]
    #[DataProvider('getIntDataProvider')]
    public function getIntReturnsCorrectValue(array $data, string $key, int $default, int $expected): void
    {
        $result = TypedArrayParser::getInt($data, $key, $default);
        $this->assertSame($expected, $result);
    }

    /**
     * @return array<string, array{array<string, mixed>, string, int, int}>
     */
    public static function getIntDataProvider(): array
    {
        return [
            'existing integer' => [['key' => 42], 'key', 0, 42],
            'numeric string' => [['key' => '123'], 'key', 0, 123],
            'negative numeric string' => [['key' => '-5'], 'key', 0, -5],
            'float truncates' => [['key' => 3.7], 'key', 0, 3],
            'missing key uses default' => [[], 'key', 99, 99],
            'null value uses default' => [['key' => null], 'key', 99, 99],
            'non-numeric string uses default' => [['key' => 'abc'], 'key', 99, 99],
            'array uses default' => [['key' => [1, 2]], 'key', 99, 99],
            'zero is valid' => [['key' => 0], 'key', 99, 0],
        ];
    }

    #[Test]
    #[DataProvider('getFloatDataProvider')]
    public function getFloatReturnsCorrectValue(array $data, string $key, float $default, float $expected): void
    {
        $result = TypedArrayParser::getFloat($data, $key, $default);
        $this->assertSame($expected, $result);
    }

    /**
     * @return array<string, array{array<string, mixed>, string, float, float}>
     */
    public static function getFloatDataProvider(): array
    {
        return [
            'existing float' => [['key' => 3.14], 'key', 0.0, 3.14],
            'integer converts to float' => [['key' => 42], 'key', 0.0, 42.0],
            'numeric string' => [['key' => '3.14'], 'key', 0.0, 3.14],
            'missing key uses default' => [[], 'key', 1.5, 1.5],
            'null value uses default' => [['key' => null], 'key', 1.5, 1.5],
            'non-numeric string uses default' => [['key' => 'abc'], 'key', 1.5, 1.5],
        ];
    }

    #[Test]
    #[DataProvider('getBoolDataProvider')]
    public function getBoolReturnsCorrectValue(array $data, string $key, bool $default, bool $expected): void
    {
        $result = TypedArrayParser::getBool($data, $key, $default);
        $this->assertSame($expected, $result);
    }

    /**
     * @return array<string, array{array<string, mixed>, string, bool, bool}>
     */
    public static function getBoolDataProvider(): array
    {
        return [
            'true boolean' => [['key' => true], 'key', false, true],
            'false boolean' => [['key' => false], 'key', true, false],
            'string 1' => [['key' => '1'], 'key', false, true],
            'string true' => [['key' => 'true'], 'key', false, true],
            'string True' => [['key' => 'True'], 'key', false, true],
            'string yes' => [['key' => 'yes'], 'key', false, true],
            'string on' => [['key' => 'on'], 'key', false, true],
            'string 0' => [['key' => '0'], 'key', true, false],
            'string false' => [['key' => 'false'], 'key', true, false],
            'integer 1' => [['key' => 1], 'key', false, true],
            'integer 0' => [['key' => 0], 'key', true, false],
            'missing key uses default true' => [[], 'key', true, true],
            'missing key uses default false' => [[], 'key', false, false],
            'null value uses default' => [['key' => null], 'key', true, true],
        ];
    }

    #[Test]
    #[DataProvider('getArrayDataProvider')]
    public function getArrayReturnsCorrectValue(array $data, string $key, array $default, array $expected): void
    {
        $result = TypedArrayParser::getArray($data, $key, $default);
        $this->assertSame($expected, $result);
    }

    /**
     * @return array<string, array{array<string, mixed>, string, array<mixed>, array<mixed>}>
     */
    public static function getArrayDataProvider(): array
    {
        return [
            'existing array' => [['key' => [1, 2, 3]], 'key', [], [1, 2, 3]],
            'associative array' => [['key' => ['a' => 1]], 'key', [], ['a' => 1]],
            'empty array is valid' => [['key' => []], 'key', [1, 2], []],
            'missing key uses default' => [[], 'key', ['default'], ['default']],
            'null value uses default' => [['key' => null], 'key', ['default'], ['default']],
            'string uses default' => [['key' => 'not array'], 'key', ['default'], ['default']],
        ];
    }

    #[Test]
    #[DataProvider('getStringArrayDataProvider')]
    public function getStringArrayReturnsCorrectValue(array $data, string $key, array $default, array $expected): void
    {
        $result = TypedArrayParser::getStringArray($data, $key, $default);
        $this->assertSame($expected, $result);
    }

    /**
     * @return array<string, array{array<string, mixed>, string, array<string>, array<string>}>
     */
    public static function getStringArrayDataProvider(): array
    {
        return [
            'array of strings' => [['key' => ['a', 'b', 'c']], 'key', [], ['a', 'b', 'c']],
            'filters non-strings' => [['key' => ['a', 1, 'b', null, 'c']], 'key', [], ['a', 'b', 'c']],
            'mixed array returns only strings' => [['key' => [1, 2, 3]], 'key', [], []],
            'missing key uses default' => [[], 'key', ['default'], ['default']],
            'null value uses default' => [['key' => null], 'key', ['default'], ['default']],
            'string value uses default' => [['key' => 'not array'], 'key', ['default'], ['default']],
        ];
    }
}

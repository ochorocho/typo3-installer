<?php

declare(strict_types=1);

namespace TYPO3\Installer\Tests\Unit\Api;

use Ochorocho\PhpCliDetector\BinaryValidationResult;
use Ochorocho\PhpCliDetector\PhpCliDetector;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use TYPO3\Installer\Api\PhpDetectionController;

class PhpDetectionControllerTest extends TestCase
{
    /**
     * @return array<string, array{mixed}>
     */
    public static function invalidPathProvider(): array
    {
        return [
            'missing' => [null],
            'no string' => [['/usr/bin/php']],
            'empty' => ['  '],
            'relative' => ['../php'],
            'command' => ['/usr/bin/php; id'],
            'command substitution' => ['/usr/bin/$(id)'],
            'argument' => ['/usr/bin/php -r'],
            'line break' => ["/usr/bin/php\nid"],
            'stream' => ['phar:///usr/bin/php'],
        ];
    }

    #[Test]
    #[DataProvider('invalidPathProvider')]
    public function invalidPathIsNeverExecuted(mixed $path): void
    {
        $detector = $this->createMock(PhpCliDetector::class);
        $detector->expects(self::never())->method('validateBinaryWithDetails');

        self::assertSame(400, $this->validate($detector, $path)[0]);
    }

    #[Test]
    public function matchingBinaryIsValid(): void
    {
        [$status, $data] = $this->validate($this->createDetector(BinaryValidationResult::success(PHP_VERSION, null, 'cli')), ' /opt/php@8.4/bin/php ');

        self::assertSame(200, $status);
        self::assertTrue($data['valid']);
        self::assertTrue($data['matchesFpm']);
    }

    #[Test]
    public function otherVersionIsReported(): void
    {
        $data = $this->validate($this->createDetector(BinaryValidationResult::success('7.4.0')), '/usr/bin/php')[1];

        self::assertTrue($data['valid']);
        self::assertFalse($data['matchesFpm']);
    }

    #[Test]
    public function cgiBinaryIsValid(): void
    {
        $result = BinaryValidationResult::wrapperScript('/usr/bin/php-cgi', PHP_VERSION, 'cgi-fcgi');

        self::assertTrue($this->validate($this->createDetector($result), '/usr/bin/php-cgi')[1]['valid']);
    }

    #[Test]
    public function unusableBinaryHasAReason(): void
    {
        $data = $this->validate($this->createDetector(BinaryValidationResult::notFound('/usr/bin/php9')), '/usr/bin/php9')[1];

        self::assertFalse($data['valid']);
        self::assertSame(BinaryValidationResult::ERROR_NOT_FOUND, $data['errorCode']);
        self::assertNotEmpty($data['error']);
    }

    private function createDetector(BinaryValidationResult $result): PhpCliDetector
    {
        $detector = $this->createPartialMock(PhpCliDetector::class, ['validateBinaryWithDetails']);
        $detector->expects(self::once())->method('validateBinaryWithDetails')
            ->with(self::matchesRegularExpression('/^\S+$/'))
            ->willReturn($result);

        return $detector;
    }

    /**
     * @return array{int, array<string, mixed>}
     */
    private function validate(PhpCliDetector $detector, mixed $path): array
    {
        $response = (new PhpDetectionController($detector))->validate(Request::create(
            '/',
            'POST',
            server: ['HTTP_ORIGIN' => 'http://localhost'],
            content: json_encode(['binaryPath' => $path], JSON_THROW_ON_ERROR)
        ));

        return [$response->getStatusCode(), json_decode((string)$response->getContent(), true, flags: JSON_THROW_ON_ERROR)];
    }
}

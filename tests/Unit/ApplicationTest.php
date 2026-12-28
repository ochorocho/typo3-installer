<?php

declare(strict_types=1);

namespace TYPO3\Installer\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use TYPO3\Installer\Api\PackageController;
use TYPO3\Installer\Application;

class ApplicationTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string|null}>
     */
    public static function foreignRequestProvider(): iterable
    {
        foreach (['validate-requirements', 'test-database', 'validate-php-binary', 'install', 'delete-installer'] as $route) {
            yield $route . ' from another website' => [$route, 'https://attacker.example'];
            yield $route . ' with another scheme' => [$route, 'https://localhost'];
            yield $route . ' from a sandboxed page' => [$route, 'null'];
            yield $route . ' without origin' => [$route, null];
        }
    }

    #[Test]
    #[DataProvider('foreignRequestProvider')]
    public function requestOfAnotherWebsiteIsRejected(string $route, ?string $origin): void
    {
        $request = Request::create('/?route=api/' . $route, 'POST', server: $origin === null ? [] : ['HTTP_ORIGIN' => $origin]);

        self::assertSame(403, (new Application())->handle($request)->getStatusCode());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function urlProvider(): array
    {
        return [
            'parameter' => ['/typo3-installer.php?route=api/versions'],
            'parameter with slashes' => ['/typo3-installer.php?route=/api/versions/'],
            'path' => ['/api/versions'],
        ];
    }

    #[Test]
    #[DataProvider('urlProvider')]
    public function routeIsFoundInParameterAndPath(string $url): void
    {
        $controller = $this->createMock(PackageController::class);
        $controller->expects(self::once())->method('versions');

        $this->createApplication($controller)->handle(Request::create($url));
    }

    #[Test]
    public function unknownRouteIsNotFound(): void
    {
        $response = (new Application())->handle(Request::create('/?route=api/unknown'));

        self::assertSame(404, $response->getStatusCode());
        $this->assertSecurityHeaders($response);
    }

    #[Test]
    public function invalidInputIsExplained(): void
    {
        $response = $this->handleWithException(new \InvalidArgumentException('The URL is invalid'));

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('The URL is invalid', (string)$response->getContent());
    }

    #[Test]
    public function internalErrorIsOnlyLogged(): void
    {
        $log = (string)tempnam(sys_get_temp_dir(), 'installer-log');
        $previous = ini_set('error_log', $log);
        try {
            $response = $this->handleWithException(new \RuntimeException('Secret in /var/www/config.php'));

            self::assertSame(500, $response->getStatusCode());
            self::assertStringNotContainsString('Secret', (string)$response->getContent());
            self::assertStringContainsString('Secret', (string)file_get_contents($log));
            $this->assertSecurityHeaders($response);
        } finally {
            ini_set('error_log', (string)$previous);
            unlink($log);
        }
    }

    private function assertSecurityHeaders(Response $response): void
    {
        self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        self::assertSame('DENY', $response->headers->get('X-Frame-Options'));
        self::assertSame('no-referrer', $response->headers->get('Referrer-Policy'));
        self::assertStringContainsString('no-store', (string)$response->headers->get('Cache-Control'));
    }

    private function handleWithException(\Exception $exception): Response
    {
        $controller = $this->createStub(PackageController::class);
        $controller->method('versions')->willThrowException($exception);

        return $this->createApplication($controller)->handle(Request::create('/?route=api/versions'));
    }

    private function createApplication(PackageController $controller): Application
    {
        $application = new Application();
        (new \ReflectionProperty($application, 'packageController'))->setValue($application, $controller);

        return $application;
    }
}

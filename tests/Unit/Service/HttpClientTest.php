<?php

declare(strict_types=1);

namespace TYPO3\Installer\Tests\Unit\Service;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TYPO3\Installer\Service\HttpClient;

class HttpClientTest extends TestCase
{
    private const URL = 'https://packagist.example/p2/typo3/cms-core.json';

    #[Test]
    public function temporaryErrorIsRepeated(): void
    {
        $handler = new MockHandler([
            new ConnectException('Timeout', new Request('GET', self::URL)),
            new Response(503),
            new Response(200, [], '{"packages": []}'),
        ]);

        self::assertSame(['packages' => []], (new HttpClient($handler))->getJson(self::URL));
    }

    #[Test]
    public function tooManyRequestsAreRepeated(): void
    {
        $handler = new MockHandler([new Response(429), new Response(200, [], '{"a": 1}')]);

        self::assertSame(['a' => 1], (new HttpClient($handler))->getJson(self::URL));
    }

    #[Test]
    public function missingConnectionIsNoResult(): void
    {
        $error = new ConnectException('No connection', new Request('GET', self::URL));

        self::assertNull((new HttpClient(new MockHandler([$error, $error, $error])))->getJson(self::URL));
    }

    #[Test]
    public function permanentErrorIsNotRepeated(): void
    {
        $handler = new MockHandler([new Response(404), new Response(200, [], '{}')]);

        self::assertNull((new HttpClient($handler))->getJson(self::URL));
        self::assertCount(1, $handler);
    }

    #[Test]
    public function responseIsOnlyLoadedOnce(): void
    {
        $handler = new MockHandler([new Response(200, [], '{"a": 1}'), new Response(200, [], '{"a": 2}')]);
        $client = new HttpClient($handler);

        $client->getJson(self::URL);

        self::assertSame(['a' => 1], $client->getJson(self::URL));
        self::assertSame(['a' => 2], $client->getJson(self::URL, false));
    }

    #[Test]
    public function errorIsNotCached(): void
    {
        $client = new HttpClient(new MockHandler([new Response(404), new Response(200, [], '{"a": 1}')]));

        $client->getJson(self::URL);

        self::assertSame(['a' => 1], $client->getJson(self::URL));
    }

    #[Test]
    public function invalidJsonIsNoResult(): void
    {
        $client = new HttpClient(new MockHandler([new Response(200, [], '<html>Maintenance</html>')]));

        self::assertNull($client->getJson(self::URL));
    }

    #[Test]
    public function preloadedResponsesAreUsedAndFailedOnesLoadedAgain(): void
    {
        $handler = new MockHandler([
            new Response(200, [], '{"a": 1}'),
            new Response(404),
            new Response(200, [], '{"b": 1}'),
        ]);
        $client = new HttpClient($handler);

        $client->preWarmCache([self::URL, self::URL . '?b']);

        self::assertCount(1, $handler);
        self::assertSame(['a' => 1], $client->getJson(self::URL));
        self::assertSame(['b' => 1], $client->getJson(self::URL . '?b'));
    }
}

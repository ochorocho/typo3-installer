<?php

declare(strict_types=1);

namespace TYPO3\Installer\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TYPO3\Installer\Service\AdditionalConfiguration;

class AdditionalConfigurationTest extends TestCase
{
    /**
     * @return array<string, array{array<string, string>, array<string, string>}>
     */
    public static function proxyProvider(): array
    {
        $protocolOnly = ['reverseProxyIP' => '*', 'reverseProxyHeaderMultiValue' => 'none'];

        return [
            'no proxy' => [['REMOTE_ADDR' => '203.0.113.5', 'HTTPS' => 'on'], []],
            'container network' => [
                ['REMOTE_ADDR' => '172.18.0.4', 'HTTP_X_FORWARDED_FOR' => '203.0.113.5', 'HTTP_X_FORWARDED_PROTO' => 'https'],
                ['reverseProxyIP' => '172.16.0.0/12', 'reverseProxyHeaderMultiValue' => 'last'],
            ],
            'proxy on the same server' => [
                ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_FOR' => '203.0.113.5'],
                ['reverseProxyIP' => '127.0.0.0/8', 'reverseProxyHeaderMultiValue' => 'last'],
            ],
            'private IPv6 network' => [
                ['REMOTE_ADDR' => 'fd00::2', 'HTTP_X_FORWARDED_FOR' => '2001:db8::1'],
                ['reverseProxyIP' => 'fc00::/7', 'reverseProxyHeaderMultiValue' => 'last'],
            ],
            'public proxy terminates TLS' => [
                ['REMOTE_ADDR' => '198.51.100.7', 'HTTP_HOST' => 'example.com', 'HTTP_X_FORWARDED_FOR' => '203.0.113.5', 'HTTP_X_FORWARDED_PROTO' => 'https'],
                $protocolOnly,
            ],
            'public proxy, server detects HTTPS itself' => [
                ['REMOTE_ADDR' => '198.51.100.7', 'HTTP_HOST' => 'example.com', 'HTTP_X_FORWARDED_PROTO' => 'https', 'HTTPS' => 'on'],
                [],
            ],
            'public proxy forwards the host name' => [
                ['REMOTE_ADDR' => '198.51.100.7', 'HTTP_HOST' => 'backend.internal', 'HTTP_X_FORWARDED_HOST' => 'example.com', 'HTTP_X_FORWARDED_PROTO' => 'https'],
                ['reverseProxyIP' => '198.51.100.7', 'reverseProxyHeaderMultiValue' => 'last'],
            ],
            'visitor in a private network, address already replaced' => [
                ['REMOTE_ADDR' => '192.168.1.20', 'HTTP_X_FORWARDED_FOR' => '192.168.1.20', 'HTTP_X_FORWARDED_PROTO' => 'https'],
                $protocolOnly,
            ],
            'plain HTTP through a public proxy' => [
                ['REMOTE_ADDR' => '198.51.100.7', 'HTTP_X_FORWARDED_FOR' => '203.0.113.5', 'HTTP_X_FORWARDED_PROTO' => 'http'],
                [],
            ],
        ];
    }

    /**
     * @param array<string, string> $server
     * @param array<string, string> $expected
     */
    #[Test]
    #[DataProvider('proxyProvider')]
    public function onlyTheDetectedProxyIsTrusted(array $server, array $expected): void
    {
        $configuration = new AdditionalConfiguration('https://example.com', $server);

        self::assertSame($expected, $configuration->getReverseProxySettings());
    }

    /**
     * @return array<string, array{string, string, bool}>
     */
    public static function hostProvider(): array
    {
        return [
            'same host' => ['https://example.com/', 'example.com', true],
            'www added' => ['https://example.com', 'www.example.com', true],
            'www removed' => ['https://www.example.com', 'example.com', true],
            'custom port' => ['http://localhost:8080', 'localhost:8080', true],
            'default port' => ['https://example.com:443', 'example.com', true],
            'other host' => ['https://example.com', 'example.com.attacker.test', false],
            'dot is no wildcard' => ['https://example.com', 'exampleXcom', false],
            'invalid URL' => ['', 'example.com', false],
        ];
    }

    #[Test]
    #[DataProvider('hostProvider')]
    public function onlyTheHostOfTheSiteIsTrusted(string $baseUrl, string $host, bool $expected): void
    {
        $settings = $this->evaluate(new AdditionalConfiguration($baseUrl, []));

        // The same check as in \TYPO3\CMS\Core\Middleware\VerifyHostHeader
        self::assertSame($expected, (bool)preg_match('/^' . $settings['trustedHostsPattern'] . '$/i', $host));
    }

    #[Test]
    public function generatedFileContainsNoProxySettingsWithoutProxy(): void
    {
        $settings = $this->evaluate(new AdditionalConfiguration("https://example.com/?'.phpinfo().'", []));

        self::assertSame(['trustedHostsPattern', 'displayErrors', 'SystemResources'], array_keys($settings));
        self::assertSame(-1, $settings['displayErrors']);
    }

    /**
     * @return array<string, mixed>
     */
    private function evaluate(AdditionalConfiguration $configuration): array
    {
        $backup = $GLOBALS['TYPO3_CONF_VARS'] ?? null;
        $GLOBALS['TYPO3_CONF_VARS'] = [];
        eval(substr($configuration->render(), strlen('<?php')));
        $settings = $GLOBALS['TYPO3_CONF_VARS']['SYS'];
        $GLOBALS['TYPO3_CONF_VARS'] = $backup;

        return $settings;
    }
}

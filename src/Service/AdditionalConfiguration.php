<?php

declare(strict_types=1);

namespace TYPO3\Installer\Service;

use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Creates the content of config/system/additional.php for the installed site
 */
final class AdditionalConfiguration
{
    /**
     * @param array<mixed> $server $_SERVER of the installation request
     */
    public function __construct(
        private readonly string $baseUrl,
        private readonly array $server
    ) {}

    public function render(): string
    {
        $settings = [
            'trustedHostsPattern' => $this->getTrustedHostsPattern(),
            ...$this->getReverseProxySettings(),
            'displayErrors' => -1,
        ];

        $content = "<?php\n\n";
        foreach ($settings as $name => $value) {
            $content .= sprintf("\$GLOBALS['TYPO3_CONF_VARS']['SYS']['%s'] = %s;\n", $name, var_export($value, true));
        }

        return $content . "\$GLOBALS['TYPO3_CONF_VARS']['SYS']['SystemResources']['filesystemPublishingType'] = 'mirror';\n";
    }

    /**
     * Find out which proxy to trust from the installation request itself
     *
     * "last" is the entry that the trusted proxy added. Visitors can choose the
     * "first" one, because most proxies only append to the header they receive.
     *
     * @return array{reverseProxyIP?: string, reverseProxyHeaderMultiValue?: string}
     */
    public function getReverseProxySettings(): array
    {
        $forwardedFor = $this->getLastValue('HTTP_X_FORWARDED_FOR');
        $forwardedProtocol = strtolower($this->getLastValue('HTTP_X_FORWARDED_PROTO'));
        if ($forwardedFor === '' && $forwardedProtocol === '') {
            return [];
        }

        $proxyAddress = $this->getValue('REMOTE_ADDR');
        // Some web servers already replaced the address of the proxy with the one of the visitor
        if ($proxyAddress !== $forwardedFor) {
            // The address of a container or load balancer can change, its private network doesn't
            foreach (IpUtils::PRIVATE_RANGES as $range) {
                if (IpUtils::checkIp($proxyAddress, $range)) {
                    return ['reverseProxyIP' => $range, 'reverseProxyHeaderMultiValue' => 'last'];
                }
            }

            // Only the proxy knows the public host name, so the site needs its headers
            $host = $this->getHostWithPort();
            if ($proxyAddress !== ''
                && strcasecmp($this->getValue('HTTP_HOST'), $host) !== 0
                && strcasecmp($this->getLastValue('HTTP_X_FORWARDED_HOST'), $host) === 0
            ) {
                return ['reverseProxyIP' => $proxyAddress, 'reverseProxyHeaderMultiValue' => 'last'];
            }
        }

        // Public proxies like CDNs have many addresses. With "none", TYPO3 only takes
        // the protocol from the headers, never the address of the visitor or the host.
        if ($forwardedProtocol === 'https' && !$this->isHttpsDetectedByServer()) {
            return ['reverseProxyIP' => '*', 'reverseProxyHeaderMultiValue' => 'none'];
        }

        return [];
    }

    /**
     * Allow the host of the site with and without "www."
     */
    private function getTrustedHostsPattern(): string
    {
        $host = $this->getHostWithPort();
        if ($host === '') {
            return 'never-matching-host';
        }

        return '(?:www\.)?' . preg_quote(preg_replace('/^www\./i', '', $host) ?? $host, '/');
    }

    /**
     * Browsers send the port in the Host header if it isn't the default one
     */
    private function getHostWithPort(): string
    {
        $parts = parse_url($this->baseUrl);
        $host = $parts['host'] ?? '';
        $port = $parts['port'] ?? null;
        $defaultPort = ($parts['scheme'] ?? '') === 'https' ? 443 : 80;

        return $host !== '' && $port !== null && $port !== $defaultPort ? $host . ':' . $port : $host;
    }

    private function isHttpsDetectedByServer(): bool
    {
        return !in_array(strtolower($this->getValue('HTTPS')), ['', 'off', '0'], true);
    }

    private function getLastValue(string $name): string
    {
        $values = explode(',', $this->getValue($name));

        return trim(end($values));
    }

    private function getValue(string $name): string
    {
        $value = $this->server[$name] ?? '';

        return is_string($value) ? trim($value) : '';
    }
}

<?php

declare(strict_types=1);

namespace TYPO3\Installer\Utility;

/**
 * PHP information without data of the request and the server environment
 */
class PhpInfo
{
    public static function render(): string
    {
        ob_start();
        phpinfo(INFO_GENERAL | INFO_CONFIGURATION | INFO_MODULES | INFO_LICENSE);

        return self::removeSensitiveSections((string)ob_get_clean());
    }

    /**
     * Server modules like Apache's mod_php add the environment and the request headers to INFO_MODULES.
     * In contrast to the sections of PHP extensions, their headlines have no anchor.
     */
    public static function removeSensitiveSections(string $html): string
    {
        // Values are escaped, so "<h2" is always the start of a section. Nothing is shown if the pattern fails.
        return (string)preg_replace('#<h2>(?!<a |PHP License).*?(?=<h[12]|</div></body>)#s', '', $html);
    }
}

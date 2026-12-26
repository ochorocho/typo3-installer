<?php

declare(strict_types=1);

namespace TYPO3\Installer\Api;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use TYPO3\Installer\Service\InstallationInfoService;
use TYPO3\Installer\Service\PhpBinaryResolver;

/**
 * Controller for installation info endpoint
 */
class InfoController extends AbstractController
{
    private InstallationInfoService $infoService;
    private PhpBinaryResolver $phpBinaryResolver;

    public function __construct(
        ?InstallationInfoService $infoService = null,
        ?PhpBinaryResolver $phpBinaryResolver = null
    ) {
        $this->infoService = $infoService ?? new InstallationInfoService();
        $this->phpBinaryResolver = $phpBinaryResolver ?? new PhpBinaryResolver();
    }

    public function getInfo(Request $request): JsonResponse
    {
        $info = $this->infoService->getInfo();
        $phpDetection = $this->phpBinaryResolver->resolve();

        return $this->successResponse([
            'installPath' => $info['installPath'],
            'webDir' => $info['webDir'],
            'pharPath' => $info['pharPath'],
            'isRunningFromPhar' => $info['isRunningFromPhar'],
            'composerPath' => $info['composerPath'],
            'validation' => $info['validation'],
            'phpVersion' => $phpDetection->fpmVersion,
            'cliVersion' => $phpDetection->cliVersion,
            'phpBinary' => $phpDetection->cliBinary,
            'phpMismatch' => $phpDetection->mismatch,
        ]);
    }

    public function getPhpInfo(Request $request): Response
    {
        // Restrict to non-sensitive sections. Explicitly drop INFO_ENVIRONMENT
        // and INFO_VARIABLES so the response cannot leak $_SERVER, $_ENV,
        // request headers (Cookie, Authorization), or document/script paths.
        ob_start();
        phpinfo(INFO_GENERAL | INFO_CONFIGURATION | INFO_MODULES | INFO_LICENSE);
        $phpinfo = ob_get_clean();

        return new Response($phpinfo ?: '', 200, [
            'Content-Type' => 'text/html; charset=utf-8',
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }

    public function getDatabaseDrivers(Request $request): JsonResponse
    {
        $drivers = [];

        // MySQL / MariaDB via mysqli
        if (extension_loaded('mysqli')) {
            $drivers[] = [
                'value' => 'mysqli',
                'label' => 'MySQL / MariaDB (mysqli)',
                'defaultPort' => 3306,
            ];
        }

        // MySQL / MariaDB via PDO
        if (extension_loaded('pdo_mysql')) {
            $drivers[] = [
                'value' => 'pdo_mysql',
                'label' => 'MySQL / MariaDB (PDO)',
                'defaultPort' => 3306,
            ];
        }

        // PostgreSQL via PDO
        if (extension_loaded('pdo_pgsql')) {
            $drivers[] = [
                'value' => 'pdo_pgsql',
                'label' => 'PostgreSQL',
                'defaultPort' => 5432,
            ];
        }

        // SQLite via PDO (mainly for testing)
        if (extension_loaded('pdo_sqlite')) {
            $drivers[] = [
                'value' => 'pdo_sqlite',
                'label' => 'SQLite',
                'defaultPort' => null,
            ];
        }

        return $this->successResponse([
            'drivers' => $drivers,
        ]);
    }
}

<?php

declare(strict_types=1);

namespace TYPO3\Installer\Api;

use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;
use TYPO3\Installer\Model\InstallationConfig;
use TYPO3\Installer\Service\InstallationInfoService;
use TYPO3\Installer\Service\Typo3Installer;

/**
 * Controller for TYPO3 installation
 */
class InstallController extends AbstractController
{
    /**
     * Seconds without an event before the stream sends a comment, so proxies keep it open
     */
    private const KEEPALIVE_INTERVAL_SEC = 5;

    private Typo3Installer $installer;
    private InstallationInfoService $infoService;
    private ?string $statusFileOverride;
    private ?string $logFileOverride;
    private float $lastEventAt = 0.0;
    private ?string $resolvedStateDir = null;

    /** @var resource|null */
    private $lockHandle;

    public function __construct(
        ?Typo3Installer $installer = null,
        ?string $statusFile = null,
        ?string $logFile = null,
        ?InstallationInfoService $infoService = null,
        /** Seconds until the status file has to exist */
        private readonly int $streamStartTimeout = 10
    ) {
        $this->installer = $installer ?? new Typo3Installer();
        $this->infoService = $infoService ?? new InstallationInfoService();
        $this->statusFileOverride = $statusFile;
        $this->logFileOverride = $logFile;
    }

    private function getStateDirectory(): string
    {
        return $this->resolvedStateDir ??= $this->infoService->getStateDirectory();
    }

    /**
     * Public-style accessors so install/status/stream all see the same path.
     */
    private function statusFilePath(): string
    {
        return $this->statusFileOverride ?? $this->getStateDirectory() . '/status.json';
    }

    private function lockFilePath(): string
    {
        return dirname($this->statusFilePath()) . '/install.lock';
    }

    private function logFilePath(): string
    {
        return $this->logFileOverride ?? $this->getStateDirectory() . '/log.txt';
    }

    public function install(Request $request): JsonResponse
    {
        if (($denied = $this->assertSameOrigin($request)) !== null) {
            return $denied;
        }

        $data = $this->parseJsonBody($request);

        if ($data instanceof JsonResponse) {
            return $data;
        }

        try {
            $config = InstallationConfig::fromArray($data);

            if ($config->packages === []) {
                return $this->errorResponse('No packages selected for installation');
            }

            if (($reason = $this->getRefusalReason()) !== null) {
                return $this->errorResponse($reason, 409);
            }

            if (!$this->acquireInstallLock()) {
                return $this->errorResponse('An installation is already running', 409);
            }

            // Reset the log file so stale output from a previous install doesn't
            // leak into the SSE stream. Status file is overwritten a line below.
            // Calling logFilePath() here forces lazy state-dir resolution and
            // surfaces a clear error if neither candidate location is writable.
            @file_put_contents($this->logFilePath(), '');

            // Initialize status immediately
            $this->updateStatus([
                'progress' => 0,
                'currentTask' => 'Starting installation...',
                'completed' => false,
                'error' => null,
            ]);

            // Create response first
            $response = $this->successResponse(['message' => 'Installation started']);

            // Send response immediately if possible (FPM)
            if (function_exists('fastcgi_finish_request')) {
                // Send headers and body
                $response->send();
                // Flush output and close connection to client
                fastcgi_finish_request();
                // Now run the installation (client won't wait)
                $this->runInstallation($config);
            } else {
                // Fallback: Use ignore_user_abort and output buffering
                ignore_user_abort(true);
                set_time_limit(0);

                // Send response with Connection: close to hint client to stop waiting
                $response->headers->set('Connection', 'close');
                $response->headers->set('Content-Length', (string)strlen($response->getContent() ?: ''));
                $response->send();

                // Flush all output buffers
                if (ob_get_level() > 0) {
                    ob_end_flush();
                }
                flush();

                // Run installation after response is sent
                $this->runInstallation($config);
            }

            return $response;
        } catch (\Exception $e) {
            return $this->errorResponse($e->getMessage());
        }
    }

    /**
     * Delete the installer and its state files after a finished installation
     */
    public function deleteInstaller(Request $request): JsonResponse
    {
        if (($denied = $this->assertSameOrigin($request)) !== null) {
            return $denied;
        }

        $installerFile = $this->infoService->getPharPath();
        $isCompleted = ($this->readStatus()['completed'] ?? null) === true;
        if ($installerFile === null || !$isCompleted || $this->isInstallationRunning()) {
            return $this->errorResponse('The installer can only be deleted after a finished installation', 409);
        }

        // Classes can't be loaded from the file anymore once it is deleted
        $filesystem = new Filesystem();
        $stateDirectory = dirname($this->statusFilePath());
        $response = $this->successResponse();

        if (!@unlink($installerFile)) {
            return $this->errorResponse(sprintf('Could not delete %s. Please delete the file yourself.', $installerFile), 500);
        }

        try {
            $filesystem->remove($stateDirectory);
        } catch (\Throwable $e) {
            // The files are outside of the docroot and contain no secrets
            error_log('[typo3-installer] ' . $e->getMessage());
        }

        return $response;
    }

    /**
     * The installation removes existing files, so refuse it where that would destroy something
     */
    private function getRefusalReason(): ?string
    {
        if (!$this->infoService->isRunningFromPhar()) {
            return 'The installation only works with the built installer file, not from the source code';
        }

        // An unfinished attempt can be repeated, a finished or foreign installation can't
        $lastAttemptFailed = ($this->readStatus()['completed'] ?? null) === false;
        if ($this->infoService->hasExistingInstallation() && !$lastAttemptFailed) {
            return sprintf(
                'TYPO3 is already installed in %s. To install it again, delete config/system/settings.php there first.',
                $this->infoService->getInstallDirectory()
            );
        }

        return null;
    }

    /**
     * The lock is released when the PHP process ends, also after a crash
     */
    private function acquireInstallLock(): bool
    {
        if ($this->lockHandle !== null) {
            return true;
        }

        $handle = @fopen($this->lockFilePath(), 'c');
        if ($handle === false) {
            return true;
        }
        $this->lockHandle = $handle;

        // Try again for a moment, because isInstallationRunning() holds the lock briefly
        for ($attempt = 0; $attempt < 5; $attempt++) {
            if (flock($handle, LOCK_EX | LOCK_NB, $wouldBlock)) {
                return true;
            }
            usleep(50_000);
        }

        // Some file systems don't support locks: only refuse if somebody else holds it
        return $wouldBlock !== 1;
    }

    private function isInstallationRunning(): bool
    {
        $handle = @fopen($this->lockFilePath(), 'r');
        if ($handle === false) {
            return false;
        }
        $isLocked = !flock($handle, LOCK_SH | LOCK_NB, $wouldBlock) && $wouldBlock === 1;
        fclose($handle);

        return $isLocked;
    }

    /**
     * Stream installation progress via Server-Sent Events.
     *
     * Pure observer: does NOT run the install itself. The frontend is expected
     * to POST to /api/install first (which starts the install in the background
     * via `fastcgi_finish_request`) and then open this endpoint for live output.
     *
     * Why the split? On some shared hosts (observed on Manitu/Plesk) the
     * reverse proxy closes long-lived SSE responses after ~99 s regardless of
     * activity, and the streaming PHP request gets killed too — taking the
     * install down with it. By running the install in a separate, detached
     * FPM request, it survives even when the observer stream is dropped, and
     * the frontend's polling fallback can still report completion.
     */
    public function installStream(Request $request): StreamedResponse
    {
        return new StreamedResponse(function (): void {
            // Disable output buffering for SSE streaming
            // This is critical for shared hosting environments
            @ini_set('output_buffering', 'off');
            @ini_set('zlib.output_compression', 'off');
            @ini_set('implicit_flush', '1');

            while (ob_get_level() > 0) {
                ob_end_clean();
            }

            set_time_limit(0);
            ignore_user_abort(true);

            // Initial padding to break through proxy buffers immediately
            echo ': ' . str_repeat(' ', 8192) . "\n\n";
            flush();

            $this->streamObservedInstall();
        }, 200, $this->getSseHeaders());
    }

    /**
     * Tail the log + status files written by the background install, emitting
     * SSE `start`/`step`/`progress`/`output`/`complete`/`error` events until
     * the install finishes, errors out, or the client disconnects.
     *
     * Idempotent over status-file disappearance: if the frontend's polling
     * fallback (/api/status) races ahead and auto-unlinks the status file on
     * completion, we still emit `complete` from whatever we read last.
     */
    private function streamObservedInstall(): void
    {
        $maxWaitSeconds = 600;   // Safety cap — longest observed install is ~3 min.
        $pollIntervalUs = 300_000; // 300 ms

        $deadline = microtime(true) + $maxWaitSeconds;
        $startedAt = microtime(true);

        $currentStep = 'init';
        $lastProgress = -1;
        $lastLogOffset = 0;
        $startSent = false;
        $this->lastEventAt = microtime(true);

        while (microtime(true) < $deadline) {
            $this->drainLogFile($lastLogOffset, $currentStep);

            $status = $this->readStatus();
            if ($status === null) {
                // Background install hasn't written the first status yet — wait briefly.
                if (!$startSent && microtime(true) - $startedAt < $this->streamStartTimeout) {
                    usleep($pollIntervalUs);
                    continue;
                }
                // No install appears to be running. Bail with a clear error.
                $this->sendSseEvent('error', [
                    'message' => 'No installation in progress',
                    'details' => 'Call POST /api/install before opening the install-stream.',
                ]);
                return;
            }

            if (!$startSent) {
                $this->sendSseEvent('start', [
                    'message' => 'Installation starting...',
                    'step' => 'init',
                ]);
                $startSent = true;
            }

            $progressRaw = $status['progress'] ?? 0;
            $progress = is_int($progressRaw) ? $progressRaw : (int)(is_string($progressRaw) ? $progressRaw : 0);
            $taskRaw = $status['currentTask'] ?? '';
            $task = is_string($taskRaw) ? $taskRaw : '';
            $step = $this->mapProgressToStep($progress);

            if ($step !== $currentStep) {
                $this->sendSseEvent('step', [
                    'step' => $step,
                    'progress' => $progress,
                    'task' => $task,
                ]);
                $currentStep = $step;
            }

            if ($progress !== $lastProgress) {
                $this->sendSseEvent('progress', [
                    'progress' => $progress,
                    'task' => $task,
                    'step' => $step,
                ]);
                $lastProgress = $progress;
            }

            if (($status['error'] ?? null) !== null) {
                // Flush any tail output before the error event.
                $this->drainLogFile($lastLogOffset, $currentStep);
                /** @var array{message?: string, details?: string} $err */
                $err = $status['error'];
                $this->sendSseEvent('error', [
                    'message' => (string)($err['message'] ?? 'Installation failed'),
                    'details' => (string)($err['details'] ?? ''),
                ]);
                return;
            }

            if (($status['completed'] ?? false) === true) {
                // Flush any tail output before the complete event.
                $this->drainLogFile($lastLogOffset, $currentStep);
                $backendUrlRaw = $status['backendUrl'] ?? '';
                $this->sendSseEvent('complete', [
                    'message' => 'Installation complete!',
                    'backendUrl' => is_string($backendUrlRaw) ? $backendUrlRaw : '',
                ]);
                return;
            }

            if (microtime(true) - $this->lastEventAt >= self::KEEPALIVE_INTERVAL_SEC) {
                $this->sendKeepalive();
            }

            usleep($pollIntervalUs);
        }

        // The installation may still be running: end the stream without an
        // error, the client then continues with /api/status.
    }

    /**
     * Read new lines appended to the log file since $offset (which is updated
     * by reference). Emits an `output` SSE event per non-empty line.
     */
    private function drainLogFile(int &$offset, string $currentStep): void
    {
        if (!file_exists($this->logFilePath())) {
            return;
        }
        clearstatcache(false, $this->logFilePath());
        $size = @filesize($this->logFilePath());
        if ($size === false || $size <= $offset) {
            return;
        }

        $fh = @fopen($this->logFilePath(), 'rb');
        if ($fh === false) {
            return;
        }
        if (fseek($fh, $offset) !== 0) {
            fclose($fh);
            return;
        }
        $length = $size - $offset;
        if ($length < 1) {
            fclose($fh);
            return;
        }
        $chunk = @fread($fh, $length);
        fclose($fh);

        if ($chunk === false || $chunk === '') {
            return;
        }
        $offset = $size;

        foreach (explode("\n", rtrim($chunk, "\n")) as $line) {
            if ($line === '') {
                continue;
            }
            $this->sendSseEvent('output', [
                'line' => $line,
                'step' => $currentStep,
            ]);
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readStatus(): ?array
    {
        if (!file_exists($this->statusFilePath())) {
            return null;
        }
        $raw = @file_get_contents($this->statusFilePath());
        if ($raw === false || $raw === '') {
            return null;
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return null;
        }
        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * Get SSE headers
     *
     * @return array<string, string>
     */
    private function getSseHeaders(): array
    {
        return [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache, no-store',
            'Connection' => 'keep-alive',
            'X-Accel-Buffering' => 'no',              // Disable nginx buffering
            'X-Content-Type-Options' => 'nosniff',     // Prevents content-type sniffing delays
            'X-LiteSpeed-Cache-Control' => 'no-cache', // Disable LiteSpeed buffering
        ];
    }

    /**
     * Send an SSE event
     *
     * @param array<string, mixed> $data
     */
    private function sendSseEvent(string $event, array $data): void
    {
        $this->lastEventAt = microtime(true);
        echo "event: {$event}\n";
        echo 'data: ' . json_encode($data, JSON_THROW_ON_ERROR) . "\n";
        // Padding to exceed proxy buffer thresholds (4KB+)
        echo ': ' . str_repeat(' ', 4096) . "\n";
        echo "\n";

        while (ob_get_level() > 0) {
            ob_end_flush();
        }
        flush();

        if ($event === 'complete' || $event === 'error') {
            usleep(100000); // 100ms delay for final events
        }
    }

    private function sendKeepalive(): void
    {
        $this->lastEventAt = microtime(true);
        echo ": keepalive\n\n";
        flush();
    }

    /**
     * Map progress percentage to step identifier
     */
    private function mapProgressToStep(int $progress): string
    {
        if ($progress >= 98) {
            return 'finalize';
        }
        if ($progress >= 95) {
            return 'warmup';
        }
        if ($progress >= 90) {
            return 'cache';
        }
        if ($progress >= 85) {
            return 'extensions';
        }
        if ($progress >= 80) {
            return 'assets';
        }
        if ($progress >= 50) {
            return 'setup';
        }
        if ($progress >= 20) {
            return 'composer';
        }
        if ($progress >= 15) {
            return 'init';
        }

        return 'prepare';
    }

    public function getStatus(Request $request): JsonResponse
    {
        $status = $this->readStatus() ?? [
            'progress' => 0,
            'currentTask' => 'Initializing...',
            'completed' => false,
            'error' => null,
        ];
        $status['running'] = $this->isInstallationRunning();
        $status['step'] = $this->mapProgressToStep(is_int($status['progress'] ?? null) ? $status['progress'] : 0);

        // Do NOT auto-unlink on completion/error. The SSE observer
        // (installStream) may still be polling in parallel with the client's
        // fallback polling; unlinking here caused the observer to fall into
        // its "no install in progress" branch and emit a spurious onError
        // that overwrote a legitimate onComplete. The file is reset at the
        // start of the next install via updateStatus() anyway, so leftover
        // completed state doesn't leak into a fresh run.

        $response = new JsonResponse($status);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    /**
     * Run the installation process (called after response is sent to client)
     */
    private function runInstallation(InstallationConfig $config): void
    {
        // Register shutdown function to capture fatal errors (e.g. max_execution_time exceeded)
        $statusFile = $this->statusFilePath();
        register_shutdown_function(static function () use ($statusFile): void {
            $error = error_get_last();
            if ($error !== null && in_array($error['type'], [E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
                $status = [
                    'progress' => 0,
                    'currentTask' => 'Failed',
                    'completed' => false,
                    'error' => [
                        'message' => 'PHP process terminated unexpectedly: ' . $error['message'],
                        'details' => sprintf('%s in %s on line %d', $error['message'], $error['file'], $error['line']),
                    ],
                ];
                file_put_contents($statusFile, json_encode($status, JSON_THROW_ON_ERROR));
            }
        });

        $logFile = $this->logFilePath();
        $outputCallback = static function (string $line) use ($logFile): void {
            // Append raw line; installStream tails this file and emits SSE events.
            @file_put_contents($logFile, $line . "\n", FILE_APPEND | LOCK_EX);
        };

        try {
            $this->installer->install(
                $config,
                function (int $progress, string $task): void {
                    $this->updateStatus([
                        'progress' => $progress,
                        'currentTask' => $task,
                        'completed' => false,
                        'error' => null,
                    ]);
                },
                $outputCallback
            );

            $backendUrl = $this->computeBackendUrl();

            // Installation complete
            $this->updateStatus([
                'progress' => 100,
                'currentTask' => 'Installation complete',
                'completed' => true,
                'error' => null,
                'backendUrl' => $backendUrl,
            ]);

            // Wipe the log file on success — its subprocess output (composer
            // resolution, file paths, env hints) is no longer needed and we
            // shouldn't let it linger on the host. Keep the small status file
            // so late /api/status pollers still see the success outcome; the
            // next install overwrites it anyway.
            @file_put_contents($this->logFilePath(), '');
        } catch (\Throwable $e) {
            // Log the full trace server-side; never expose it to the client.
            // Stack traces can include argument values such as $adminPassword
            // and $dbPassword on hosts where zend.exception_ignore_args is off.
            error_log(sprintf(
                '[typo3-installer] Installation failed: %s%s%s',
                $e->getMessage(),
                PHP_EOL,
                $e->getTraceAsString()
            ));
            $this->updateStatus([
                'progress' => 0,
                'currentTask' => 'Failed',
                'completed' => false,
                'error' => [
                    'message' => $e->getMessage(),
                    'details' => $e->getFile(),
                ],
            ]);
        }
    }

    /**
     * Compute the TYPO3 backend URL based on the current request URI.
     *
     * Falls back through multiple $_SERVER variables since DOCUMENT_URI
     * is not available on all hosting environments (e.g. some LiteSpeed setups).
     *
     * Defends against a hostile reverse proxy injecting an absolute URL or
     * scheme into DOCUMENT_URI: the result is always a relative path under
     * the current origin (starts with '/', no scheme, no '//' authority).
     */
    private function computeBackendUrl(): string
    {
        $documentUri = $_SERVER['DOCUMENT_URI'] ?? $_SERVER['SCRIPT_NAME'] ?? $_SERVER['PHP_SELF'] ?? null;
        $documentUri = is_string($documentUri) ? $documentUri : '/';
        $basePath = dirname(explode('.phar', $documentUri)[0]);
        if ($basePath === '.' || $basePath === '') {
            $basePath = '/';
        }
        $candidate = rtrim($basePath, '/') . '/typo3/';

        // Reject anything that escapes a same-origin relative path. If the
        // proxy injected a scheme, an authority, or control characters, fall
        // back to a hardcoded relative URL.
        if (!str_starts_with($candidate, '/') || str_starts_with($candidate, '//') || preg_match('/[\x00-\x1f:]/', $candidate)) {
            return '/typo3/';
        }

        return $candidate;
    }

    /**
     * @param array<string, mixed> $status
     */
    private function updateStatus(array $status): void
    {
        // Replace the file in one step, so readers never see a partly written one
        $file = $this->statusFilePath();
        $temporaryFile = $file . '.tmp';
        file_put_contents($temporaryFile, json_encode($status, JSON_THROW_ON_ERROR));
        rename($temporaryFile, $file);
    }
}

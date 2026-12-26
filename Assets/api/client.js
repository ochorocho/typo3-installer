/**
 * Custom error class for API errors with additional context
 */
class ApiError extends Error {
    constructor(message, details = {}) {
        super(message);
        this.name = 'ApiError';
        this.details = details;
        this.isNetworkError = details.isNetworkError || false;
        this.isTimeout = details.isTimeout || false;
        this.statusCode = details.statusCode || null;
        this.endpoint = details.endpoint || null;
    }

    /**
     * Get a user-friendly error message with suggested action
     */
    getUserMessage() {
        if (this.isNetworkError) {
            return 'Network connection failed. Please check your internet connection and try again.';
        }
        if (this.isTimeout) {
            return 'The request timed out. The server might be busy. Please try again.';
        }
        if (this.statusCode === 500) {
            return 'A server error occurred. Please check the server logs for more details.';
        }
        if (this.statusCode === 404) {
            return 'The requested resource was not found. Please refresh the page and try again.';
        }
        return this.message || 'An unexpected error occurred. Please try again.';
    }
}

class ApiClient {
    constructor(baseUrl = '') {
        const url = new URL(window.location.href);
        // Strip any existing query string from pathname
        this.baseUrl = url.origin + url.pathname.split('?')[0].replace(/\/$/, '');
        this.defaultTimeout = 30000; // 30 seconds
    }

    /**
     * Build URL with route query parameter
     * @param {string} route - The API route (e.g., '/api/versions')
     * @returns {string} Full URL with route query parameter
     */
    buildUrl(route) {
        const cleanRoute = route.startsWith('/') ? route.substring(1) : route;
        return `${this.baseUrl}?route=${cleanRoute}`;
    }

    /**
     * Make an API request with timeout and error handling
     */
    async request(endpoint, options = {}) {
        const url = this.buildUrl(endpoint);
        const timeout = options.timeout || this.defaultTimeout;
        const externalSignal = options.signal;

        // Create abort controller for timeout
        const timeoutController = new AbortController();
        const timeoutId = setTimeout(() => timeoutController.abort(), timeout);

        // Combine external signal with timeout signal
        let combinedSignal;
        if (externalSignal) {
            if (typeof AbortSignal.any === 'function') {
                combinedSignal = AbortSignal.any([timeoutController.signal, externalSignal]);
            } else {
                // Fallback: create new controller that aborts when either signal aborts
                const combinedController = new AbortController();
                const abort = () => combinedController.abort();

                if (timeoutController.signal.aborted || externalSignal.aborted) {
                    combinedController.abort();
                } else {
                    timeoutController.signal.addEventListener('abort', abort, { once: true });
                    externalSignal.addEventListener('abort', abort, { once: true });
                }
                combinedSignal = combinedController.signal;
            }
        } else {
            combinedSignal = timeoutController.signal;
        }

        const config = {
            headers: {
                'Content-Type': 'application/json',
                ...options.headers
            },
            signal: combinedSignal,
            ...options
        };

        // Remove our custom options from fetch config
        delete config.timeout;
        delete config.signal;
        config.signal = combinedSignal;

        try {
            const response = await fetch(url, config);
            clearTimeout(timeoutId);

            // Try to parse JSON response
            let data;
            const contentType = response.headers.get('content-type');
            if (contentType && contentType.includes('application/json')) {
                try {
                    data = await response.json();
                } catch (parseError) {
                    throw new ApiError('Invalid JSON response from server', {
                        endpoint,
                        statusCode: response.status,
                        parseError: parseError.message
                    });
                }
            } else {
                // Non-JSON response - likely an error page
                const text = await response.text();
                throw new ApiError('Server returned an unexpected response', {
                    endpoint,
                    statusCode: response.status,
                    responsePreview: text.substring(0, 200)
                });
            }

            if (!response.ok) {
                throw new ApiError(data.message || `Request failed with status ${response.status}`, {
                    endpoint,
                    statusCode: response.status,
                    serverError: data.error || null,
                    details: data.details || null
                });
            }

            return data;
        } catch (error) {
            clearTimeout(timeoutId);

            // Handle abort - distinguish between timeout and external signal
            if (error.name === 'AbortError') {
                // If external signal was aborted, re-throw as AbortError (not timeout)
                if (externalSignal?.aborted) {
                    throw error;
                }
                // Otherwise it's a timeout
                throw new ApiError('Request timed out', {
                    endpoint,
                    isTimeout: true
                });
            }

            // Handle network errors
            if (error instanceof TypeError && error.message.includes('fetch')) {
                throw new ApiError('Network connection failed', {
                    endpoint,
                    isNetworkError: true,
                    originalError: error.message
                });
            }

            // Re-throw ApiError as-is
            if (error instanceof ApiError) {
                throw error;
            }

            // Wrap other errors
            throw new ApiError(error.message || 'An unexpected error occurred', {
                endpoint,
                originalError: error.toString()
            });
        }
    }

    async getVersions() {
        return this.request('/api/versions', {
            method: 'POST'
        });
    }

    async getPackages(typo3Version) {
        return this.request('/api/packages', {
            method: 'POST',
            body: JSON.stringify({ typo3Version }),
            timeout: 60000 // 60 seconds for package fetching
        });
    }

    async validateRequirements(packages, typo3Version, options = {}) {
        return this.request('/api/validate-requirements', {
            method: 'POST',
            body: JSON.stringify({ packages, typo3Version }),
            timeout: 60000, // 60 seconds for requirements validation
            signal: options.signal
        });
    }

    async testDatabase(config) {
        return this.request('/api/test-database', {
            method: 'POST',
            body: JSON.stringify(config),
            timeout: 15000 // 15 seconds for database test
        });
    }

    async getStatus() {
        return this.request('/api/status', {
            method: 'GET',
            timeout: 10000 // 10 seconds for status check
        });
    }

    async deleteInstaller() {
        return this.request('/api/delete-installer', { method: 'POST' });
    }

    async getInfo() {
        return this.request('/api/info', {
            method: 'GET'
        });
    }

    async getPhpInfo() {
        const url = this.buildUrl('/api/phpinfo');
        const response = await fetch(url);
        if (!response.ok) {
            throw new ApiError('Failed to load PHP info', { statusCode: response.status });
        }
        return response.text();
    }

    async getDatabaseDrivers() {
        return this.request('/api/database-drivers', {
            method: 'GET'
        });
    }

    async detectPhp(options = {}) {
        return this.request('/api/detect-php', {
            method: 'POST',
            signal: options.signal
        });
    }

    async validatePhpBinary(binaryPath) {
        return this.request('/api/validate-php-binary', {
            method: 'POST',
            body: JSON.stringify({ binaryPath })
        });
    }

    /**
     * Start installation with SSE streaming
     * Returns an object with EventSource and control methods
     *
     * @param {Object} config Installation configuration
     * @param {Object} callbacks Event callbacks: onOutput, onProgress, onStep, onComplete, onError
     * @returns {Object} Control object with close() method
     */
    installWithStreaming(config, callbacks = {}) {
        const STALL_TIMEOUT_MS = 10000;
        const streamUrl = this.buildUrl('/api/install-stream');
        const startUrl = this.buildUrl('/api/install');

        // Use fetch with POST to send config, then read as stream
        const controller = new AbortController();
        let receivedData = false;
        let stallTimer = null;
        let fellBackToPolling = false;
        let finished = false;
        let closed = false;

        const startPolling = () => {
            if (fellBackToPolling || finished || closed) return;
            fellBackToPolling = true;
            clearTimeout(stallTimer);
            this._pollInstallationStatus(callbacks, () => closed);
        };

        // Start stall detection timer — if no SSE data arrives within
        // STALL_TIMEOUT_MS, abort the stream and fall back to polling
        stallTimer = setTimeout(() => {
            if (!receivedData && !fellBackToPolling) {
                console.warn('SSE stall detected — falling back to polling');
                startPolling();
                controller.abort();
            }
        }, STALL_TIMEOUT_MS);

        // Step 1: kick off the install in the background via /api/install.
        // That endpoint uses fastcgi_finish_request so the install continues
        // even if the SSE stream below is dropped by a reverse proxy.
        // Step 2: open /api/install-stream purely to observe progress/output.
        const streamPromise = fetch(startUrl, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(config),
        }).then(async response => {
            const data = await response.json().catch(() => null);
            // Only an answer from the installer itself means that nothing was started.
            // After a proxy error, the installation may still be running.
            if (!response.ok && data?.error) {
                // Another request started the installation already, e.g. before a step change: follow it
                if (response.status === 409 && (await this.getStatus()).running) return;
                throw new ApiError(data.message || `Failed to start install: ${response.status}`, {
                    statusCode: response.status,
                    notStarted: true,
                });
            }
        }).then(() => fetch(streamUrl, {
            method: 'GET',
            headers: { 'Accept': 'text/event-stream' },
            signal: controller.signal,
        })).then(async response => {
            if (!response.ok) {
                clearTimeout(stallTimer);
                throw new ApiError(`Failed to start streaming: ${response.status}`, {
                    statusCode: response.status
                });
            }

            const reader = response.body.getReader();
            const decoder = new TextDecoder();
            let buffer = '';
            // Kept across chunks, because one can end between the lines of an event
            let currentEvent = null;

            try {
                while (true) {
                    const { done, value } = await reader.read();

                    if (value) {
                        buffer += decoder.decode(value, { stream: !done });

                        // Mark that we received data and cancel stall timer
                        if (!receivedData) {
                            receivedData = true;
                            clearTimeout(stallTimer);
                        }
                    }

                    // Parse SSE events from buffer
                    const lines = buffer.split('\n');
                    buffer = done ? '' : (lines.pop() || ''); // Process all lines on done

                    for (const line of lines) {
                        if (line.startsWith('event: ')) {
                            currentEvent = line.substring(7).trim();
                        } else if (line.startsWith('data: ') && currentEvent) {
                            try {
                                const data = JSON.parse(line.substring(6));
                                if (currentEvent === 'complete' || currentEvent === 'error') {
                                    finished = true;
                                }
                                this._handleSseEvent(currentEvent, data, callbacks);
                            } catch (parseError) {
                                console.warn('Failed to parse SSE data:', line);
                            }
                            currentEvent = null;
                        }
                    }

                    if (done) break;
                }
                // The stream can end early, e.g. if a proxy closes it
                startPolling();
            } catch (error) {
                if (error.name !== 'AbortError') {
                    clearTimeout(stallTimer);
                    // Mid-stream disconnect (e.g. Manitu/Plesk reverse proxy drops
                    // the long-lived HTTPS connection, or PHP-FPM's
                    // request_terminate_timeout kills the worker). The install
                    // keeps running on the server thanks to ignore_user_abort(true),
                    // and the status file is still being updated — so fall back to
                    // polling and let the user see completion instead of a failure.
                    console.warn('SSE connection dropped mid-stream — falling back to polling:', error.message);
                    startPolling();
                }
            }
        }).catch(error => {
            // If we already fell back to polling, suppress the AbortError
            if (fellBackToPolling) return;
            clearTimeout(stallTimer);
            if (error.name === 'AbortError') return;
            if (error.details?.notStarted) {
                finished = true;
                if (callbacks.onError) callbacks.onError(error);
                return;
            }
            // Same mid-stream fallback as above, in case the fetch promise itself rejects.
            console.warn('SSE fetch rejected — falling back to polling:', error.message);
            startPolling();
        });

        return {
            close: () => {
                closed = true;
                clearTimeout(stallTimer);
                controller.abort();
            },
            promise: streamPromise
        };
    }

    /**
     * Poll /api/status as a fallback when SSE streaming is stalled or unavailable.
     * Maps status data to the same callback interface as SSE streaming.
     * @private
     */
    _pollInstallationStatus(callbacks, isClosed = () => false) {
        const POLL_INTERVAL_MS = 1500;
        const STALL_TIMEOUT_MS = 120000; // 120s without progress change = stalled
        let lastStep = null;
        let lastProgress = -1;
        let lastProgressChangeTime = Date.now();

        const poll = async () => {
            try {
                const status = await this.getStatus();
                if (isClosed()) return;

                if (status.error) {
                    if (callbacks.onError) {
                        callbacks.onError(new ApiError(
                            status.error.message || 'Installation failed',
                            { details: status.error.details }
                        ));
                    }
                    return; // Stop polling
                }

                // Stall detection: a single step can take minutes on slow hosts, so
                // only count the time without progress if nothing is running anymore
                if (status.running || status.progress !== lastProgress) {
                    lastProgress = status.progress;
                    lastProgressChangeTime = Date.now();
                } else if (Date.now() - lastProgressChangeTime > STALL_TIMEOUT_MS) {
                    if (callbacks.onError) {
                        callbacks.onError(new ApiError(
                            'Installation appears to have stalled. The server may have terminated the process. ' +
                            'Check your hosting\'s PHP max_execution_time setting.',
                            { isTimeout: true }
                        ));
                    }
                    return; // Stop polling
                }

                const step = status.step;

                // Send step change event if step changed
                if (step !== lastStep) {
                    if (callbacks.onStep) {
                        callbacks.onStep({
                            step,
                            progress: status.progress,
                            task: status.currentTask,
                        });
                    }
                    lastStep = step;
                }

                // Send progress event
                if (callbacks.onProgress) {
                    callbacks.onProgress({
                        progress: status.progress,
                        task: status.currentTask,
                        step,
                    });
                }

                if (status.completed) {
                    if (callbacks.onComplete) {
                        callbacks.onComplete({
                            message: 'Installation complete!',
                            backendUrl: status.backendUrl || '',
                        });
                    }
                    return; // Stop polling
                }

                // Continue polling
                setTimeout(poll, POLL_INTERVAL_MS);
            } catch (error) {
                if (isClosed()) return;
                // Network errors during polling — retry silently
                console.warn('Status poll failed, retrying...', error.message);
                setTimeout(poll, POLL_INTERVAL_MS);
            }
        };

        // Start polling immediately
        poll();
    }

    /**
     * Handle SSE events
     * @private
     */
    _handleSseEvent(event, data, callbacks) {
        switch (event) {
            case 'start':
                if (callbacks.onStart) callbacks.onStart(data);
                break;
            case 'step':
                if (callbacks.onStep) callbacks.onStep(data);
                break;
            case 'progress':
                if (callbacks.onProgress) callbacks.onProgress(data);
                break;
            case 'output':
                if (callbacks.onOutput) callbacks.onOutput(data);
                break;
            case 'complete':
                if (callbacks.onComplete) callbacks.onComplete(data);
                break;
            case 'error':
                if (callbacks.onError) {
                    callbacks.onError(new ApiError(data.message, {
                        details: data.details
                    }));
                }
                break;
            default:
                console.log('Unknown SSE event:', event, data);
        }
    }
}

export const apiClient = new ApiClient();
export { ApiError };

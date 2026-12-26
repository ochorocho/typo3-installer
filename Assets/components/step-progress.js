import { LitElement, html } from 'lit';
import { apiClient } from '../api/client.js';
import { announce, emit, focusHeading } from './ui/shared-styles.js';
import { validateInstallationConfig, getIncompleteStepDetails } from '../utils/step-validators.js';
import './ui/section-error.js';
import './ui/terminal-output.js';
import './ui/task-list.js';

/**
 * Installation progress step with streaming output.
 * Uses global CSS from main.css (no Shadow DOM).
 * @element step-progress
 */
export class StepProgress extends LitElement {
  // Disable Shadow DOM - use light DOM for global CSS access
  createRenderRoot() { return this; }

  static properties = {
    state: { type: Object },
    tasks: { type: Array },
    canRetry: { type: Boolean },
    outputLines: { type: Array },
    currentStep: { type: String },
    cleanup: { type: Object }
  };

  constructor() {
    super();
    this.tasks = [
      { id: 'prepare', label: 'Preparing installation directory', status: 'pending' },
      { id: 'init', label: 'Initializing Composer project', status: 'pending' },
      { id: 'composer', label: 'Installing TYPO3 packages', status: 'pending' },
      { id: 'setup', label: 'Setting up TYPO3', status: 'pending' },
      { id: 'assets', label: 'Publishing assets', status: 'pending' },
      { id: 'extensions', label: 'Setting up extensions', status: 'pending' },
      { id: 'cache', label: 'Clearing caches', status: 'pending' },
      { id: 'warmup', label: 'Warming up caches', status: 'pending' },
      { id: 'finalize', label: 'Finalizing installation', status: 'pending' }
    ];
    this._streamController = null;
    this.canRetry = false;
    this.outputLines = [];
    this.currentStep = 'prepare';
    this.cleanup = { status: 'idle' };
  }

  connectedCallback() {
    super.connectedCallback();
    const install = this.state?.installation;
    if (!install?.running && !install?.completed && !install?.error) {
      this._startInstallation();
    } else if (install?.running) {
      this._startInstallation();
    } else if (install?.error) {
      this.canRetry = true;
    }
  }

  disconnectedCallback() {
    super.disconnectedCallback();
    this._closeStream();
  }

  updated(changed) {
    if (!changed.has('tasks')) return;
    const task = this.tasks.find(({ status }) => status === 'running');
    if (task && task.id !== this._announcedTask) {
      this._announcedTask = task.id;
      announce(this, task.label);
    }
  }

  _closeStream() {
    if (this._streamController) {
      this._streamController.close();
      this._streamController = null;
    }
  }

  /**
   * Validates that all required configuration fields are present.
   * State is stored in sessionStorage and cleared on completion or when the window closes.
   * @returns {{ valid: boolean, missingFields: string[] }}
   */
  _validateConfig() {
    return validateInstallationConfig(this.state);
  }

  async _startInstallation() {
    // Validate configuration before starting
    const validation = this._validateConfig();
    if (!validation.valid) {
      const missingList = validation.missingFields.join(', ');
      this._updateInstallState({
        running: false,
        error: {
          message: `Missing required fields: ${missingList}. Please go back and complete all fields. Note: Passwords are not saved after page reload for security reasons.`,
          details: null,
          isValidationError: true
        }
      });
      this.canRetry = false;
      return;
    }

    this.canRetry = false;
    this.outputLines = [];
    this.currentStep = 'prepare';
    this.tasks = this.tasks.map(t => ({ ...t, status: 'pending' }));

    this._updateInstallState({ running: true, progress: 0, currentTask: 'Starting installation...', completed: false, error: null });
    this._addOutputLine('Starting TYPO3 installation...', 'info');

    const config = this._buildConfig();
    this._closeStream();

    this._streamController = apiClient.installWithStreaming(config, {
      onStart: (data) => this._addOutputLine(`[START] ${data.message}`, 'info'),
      onStep: (data) => {
        this.currentStep = data.step;
        this._updateTaskStatus(data.step, 'running');
        this._addStepMarker(this._getStepLabel(data.step));
      },
      onProgress: (data) => {
        this._updateInstallState({ running: true, progress: data.progress, currentTask: data.task, completed: false, error: null });
        this._updateTasksFromStep(data.step, data.progress >= 100);
      },
      onOutput: (data) => this._addOutputLine(data.line),
      onComplete: (data) => {
        this._addOutputLine(`[COMPLETE] ${data.message}`, 'success');
        this._updateTasksFromStep('finalize', true);
        this._updateInstallState({ running: false, progress: 100, currentTask: 'Installation complete', completed: true, error: null, backendUrl: data.backendUrl });
        announce(this, 'Installation complete');
        // Explicitly clear session storage on successful completion
        try { sessionStorage.removeItem('typo3-installer-state'); } catch { /* ignore */ }
      },
      onError: (error) => {
        this._addOutputLine(`[ERROR] ${error.message}`, 'error');
        this.canRetry = true;
        this._updateInstallState({ running: false, error: { message: error.message, details: error.details?.details || null, isNetworkError: error.isNetworkError || false } });
      }
    });
  }

  _buildConfig() {
    return {
      packages: this.state.packages.selected,
      typo3Version: this.state.typo3Version,
      database: {
        driver: this.state.database.driver,
        host: this.state.database.host,
        port: parseInt(this.state.database.port, 10),
        name: this.state.database.name,
        user: this.state.database.user,
        password: this.state.database.password
      },
      admin: { username: this.state.admin.username, password: this.state.admin.password, email: this.state.admin.email },
      site: { name: this.state.site.name, baseUrl: this.state.site.baseUrl },
      phpBinary: this.state.phpDetection?.selectedBinary || null
    };
  }

  _updateInstallState(installData) {
    emit(this, 'state-update', { installation: { ...this.state.installation, ...installData } });
    this.requestUpdate();
  }

  _addOutputLine(text, type = null) {
    const timestamp = new Date().toLocaleTimeString('en-US', { hour12: false });
    this.outputLines = [...this.outputLines, { text, type, timestamp, step: this.currentStep }];
    this.requestUpdate();
  }

  _addStepMarker(label) {
    const timestamp = new Date().toLocaleTimeString('en-US', { hour12: false });
    this.outputLines = [...this.outputLines, { text: `=== ${label} ===`, type: 'step-marker', timestamp, step: this.currentStep, isStepMarker: true }];
    this.requestUpdate();
  }

  _getStepLabel(step) {
    const labels = { prepare: 'Preparing Installation', init: 'Initializing Composer Project', composer: 'Installing TYPO3 Packages', setup: 'Setting Up TYPO3', assets: 'Publishing Assets', extensions: 'Setting Up Extensions', cache: 'Clearing Caches', warmup: 'Warming Up Caches', finalize: 'Finalizing Installation' };
    return labels[step] || step;
  }

  _updateTaskStatus(taskId, status) {
    this.tasks = this.tasks.map(t => t.id === taskId ? { ...t, status } : t);
  }

  /** Tasks before the current step are done, the tasks after it are pending */
  _updateTasksFromStep(step, completed = false) {
    const current = this.tasks.findIndex(task => task.id === step);
    if (current === -1) return;
    this.tasks = this.tasks.map((task, index) => ({
      ...task,
      status: completed || index < current ? 'completed' : index === current ? 'running' : 'pending'
    }));
  }

  _handleRetry() {
    this._startInstallation();
    focusHeading(this);
  }

  _handleGoBack() { emit(this, 'previous-step'); }

  async _deleteInstaller() {
    if (this.cleanup.status === 'running') return;
    this.cleanup = { status: 'running' };
    try {
      await apiClient.deleteInstaller();
      this.cleanup = { status: 'done' };
      await this.updateComplete;
      this.querySelector('.installer-cleanup .alert-success')?.focus();
    } catch (error) {
      this.cleanup = { status: 'failed', message: error.message };
    }
  }

  _renderCleanup() {
    const { status, message } = this.cleanup;
    return html`
      <div class="installer-cleanup" role="status">
        ${status === 'done' ? html`
          <div class="alert alert-success" tabindex="-1">The installer was deleted from your server.</div>
        ` : html`
          <p>You don't need the installer anymore. It shows information about your server to everyone, so delete it now.</p>
          <button class="btn-outline" aria-disabled=${status === 'running' ? 'true' : 'false'} @click=${this._deleteInstaller}>
            ${status === 'running' ? 'Deleting...' : 'Delete Installer'}
          </button>
        `}
        ${status === 'failed' ? html`<t3-section-error title="Installer Not Deleted" .message=${message}></t3-section-error>` : ''}
      </div>
    `;
  }

  render() {
    const install = this.state?.installation || {};

    if (install.error) {
      const isValidationError = install.error.isValidationError;
      const incompleteSteps = isValidationError ? getIncompleteStepDetails(this.state) : [];
      return html`
        <h2>TYPO3 Installation</h2>
        <t3-section-error
          title=${isValidationError ? 'Missing Configuration' : 'Installation Failed'}
          .message=${install.error.message || 'An unexpected error occurred.'}
          .details=${install.error.details || ''}
          context=${isValidationError ? '' : 'installation'}
        ></t3-section-error>
        ${isValidationError && incompleteSteps.length > 0 ? html`
          <p>The following steps need attention:</p>
          <div class="error-actions">
            ${incompleteSteps.map(step => html`
              <button class="btn-primary" @click=${() => emit(this, 'navigate-to-step', { stepId: step.id })}>${step.name}</button>
            `)}
          </div>
        ` : html`
          <div class="error-actions">
            ${isValidationError ? '' : html`<button class="btn-primary" @click=${this._handleRetry}>Retry Installation</button>`}
            <button class="${isValidationError ? 'btn-primary' : 'btn-outline'}" @click=${this._handleGoBack}>Go Back to Configuration</button>
          </div>
        `}
        ${this.outputLines.length > 0 ? html`
          <t3-terminal-output .lines=${this.outputLines}></t3-terminal-output>
        ` : ''}
      `;
    }

    const progress = install.progress || 0;
    return html`
      <h2>${install.completed ? 'TYPO3 Installed' : 'Installing TYPO3'}</h2>
      ${install.completed ? '' : html`<p>Please wait while TYPO3 is being installed. You can follow the progress below.</p>`}

      <div class="progress-container">
        <div class="install-progress-bar" role="progressbar" aria-label="Installation progress" aria-valuenow="${progress}" aria-valuemin="0" aria-valuemax="100">
          <div class="progress-fill" style="width: ${progress}%"></div>
        </div>
        <div class="progress-text">
          <span>${install.currentTask || 'Starting...'}</span>
          <span>${progress}%</span>
        </div>
      </div>

      <t3-task-list .tasks=${this.tasks}></t3-task-list>

      ${install.completed ? html`
        <div class="success-message">
          <h3>Installation Complete!</h3>
          <div class="success-buttons">
            <a href="${install.backendUrl || '/typo3'}" class="btn-success" target="_blank">Go to TYPO3 Backend<span class="sr-only"> (opens in a new tab)</span></a>
            <a href="${this.state.site?.baseUrl || '/'}" class="btn-outline" target="_blank">Go to Frontend<span class="sr-only"> (opens in a new tab)</span></a>
          </div>
          ${this._renderCleanup()}
        </div>
      ` : ''}

      <t3-terminal-output .lines=${this.outputLines}></t3-terminal-output>
    `;
  }
}

customElements.define('step-progress', StepProgress);

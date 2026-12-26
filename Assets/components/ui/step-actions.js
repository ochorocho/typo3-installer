import { LitElement, html } from 'lit';
import { announce, emit } from './shared-styles.js';
import './spinner.js';

/**
 * Reusable step navigation actions (Back/Continue buttons).
 * Uses global CSS from main.css (no Shadow DOM).
 * @element t3-step-actions
 * @fires previous-step - When Back button is clicked
 * @fires next-step - When Continue button is clicked
 * @slot left - Additional content in the left actions area
 */
export class StepActions extends LitElement {
  // Disable Shadow DOM - use light DOM for global CSS access
  createRenderRoot() { return this; }

  static properties = {
    showBack: { type: Boolean, attribute: 'show-back' },
    canContinue: { type: Boolean, attribute: 'can-continue' },
    loading: { type: Boolean },
    continueText: { type: String, attribute: 'continue-text' },
    continueVariant: { type: String, attribute: 'continue-variant' }
  };

  constructor() {
    super();
    this.showBack = true;
    this.canContinue = true;
    this.loading = false;
    this.continueText = 'Continue';
    this.continueVariant = 'primary';
  }

  async _handleContinueClick() {
    if (this.loading) return;
    if (!this.canContinue) {
      // Force all fields to show validation errors
      emit(this, 'force-validate');
      // Emit event to highlight invalid steps when clicking disabled button
      emit(this, 'validation-failed');
      announce(this, 'This step is not complete yet');
      const step = this.parentElement;
      await step.updateComplete;
      step.querySelector('[aria-invalid="true"]')?.focus();
      return;
    }
    emit(this, 'next-step');
  }

  render() {
    const btnClass = this.continueVariant === 'success' ? 'btn-success' : 'btn-primary';
    const isDisabled = !this.canContinue || this.loading;
    return html`
      <div class="actions">
        <div class="actions-left">
          ${this.showBack ? html`
            <button class="btn-outline" @click=${() => emit(this, 'previous-step')}>Back</button>
          ` : ''}
        </div>
        <button
          class="${btnClass}"
          @click=${this._handleContinueClick}
          aria-disabled=${isDisabled ? 'true' : 'false'}
        >
          ${this.loading ? html`<ui-spinner size="small">${this.continueText}</ui-spinner>` : html`${this.continueText}`}
        </button>
      </div>
    `;
  }
}

customElements.define('t3-step-actions', StepActions);

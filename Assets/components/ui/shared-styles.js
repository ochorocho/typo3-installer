/**
 * Shared utilities for Lit components.
 * CSS styles are now in Assets/styles/main.css (no Shadow DOM).
 */

/**
 * Helper to dispatch bubbling composed events
 * @param {LitElement} element - The element dispatching the event
 * @param {string} name - Event name
 * @param {any} detail - Event detail (optional)
 */
export function emit(element, name, detail = undefined) {
  element.dispatchEvent(new CustomEvent(name, {
    bubbles: true,
    composed: true,
    detail
  }));
}

/**
 * Let screen readers read a message, without moving the focus
 * @param {HTMLElement} element
 * @param {string} message
 */
export function announce(element, message) {
  emit(element, 'announce', { message });
}

/**
 * Move the focus to the heading of a step, if the focused element is gone
 * @param {LitElement} step
 */
export async function focusHeading(step) {
  await step.updateComplete;
  const heading = step.querySelector('h2');
  if (heading) {
    heading.tabIndex = -1;
    heading.focus();
  }
}
